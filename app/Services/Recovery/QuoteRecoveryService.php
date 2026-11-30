<?php

namespace App\Services\Recovery;

use App\Enums\InsurerOutcome;
use App\Enums\LostReason;
use App\Enums\PurchaseStatus;
use App\Enums\QuoteStatus;
use App\Enums\RecoveryStatus;
use App\Models\InsurerQuoteSelection;
use App\Models\PricingRule;
use App\Models\Quotation;
use App\Models\QuotationLostReason;
use App\Models\QuoteRecovery;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Support\Money;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;

class QuoteRecoveryService
{
    public function __construct(private ActivityRecorder $activity) {}

    public function recordLost(Quotation $quotation, User $user, LostReason $reason, ?string $notes): QuoteRecovery
    {
        $lost = QuotationLostReason::query()->updateOrCreate(
            ['quotation_id' => $quotation->id],
            [
                'brand_id' => $quotation->brand_id,
                'user_id' => $user->id,
                'reason' => $reason,
                'notes' => $notes,
            ],
        );
        $this->activity->record($quotation, 'quotation.lost_reason', 'Lost reason recorded: '.$reason->label(), $quotation->customer_id);

        return $this->ensure($quotation, $reason === LostReason::Postponed ? 'postponed' : 'lost_reason', [
            'lost_reason_id' => $lost->id,
            'status' => $reason->recoverable() ? RecoveryStatus::NewOpportunity : RecoveryStatus::NotRecoverable,
            'next_action' => $reason->recoverable() ? 'Contact the customer about this quotation.' : 'No follow-up is suggested for this reason.',
            'requote_required' => false,
        ]);
    }

    public function sync(): int
    {
        $created = 0;
        QuotationLostReason::query()->with('quotation')->each(function (QuotationLostReason $lost) use (&$created): void {
            if (! $lost->quotation instanceof Quotation || $lost->quotation->recovery()->exists()) {
                return;
            }

            $this->ensure($lost->quotation, $lost->reason === LostReason::Postponed ? 'postponed' : 'lost_reason', [
                'lost_reason_id' => $lost->id,
                'status' => $lost->reason->recoverable() ? RecoveryStatus::NewOpportunity : RecoveryStatus::NotRecoverable,
                'next_action' => $lost->reason->recoverable() ? 'Contact the customer about this quotation.' : 'No follow-up is suggested for this reason.',
            ]);
            $created++;
        });

        Quotation::query()
            ->where('created_at', '<=', now()->subDay())
            ->whereNotIn('status', [QuoteStatus::Converted->value, QuoteStatus::Declined->value, QuoteStatus::Expired->value, QuoteStatus::Draft->value])
            ->whereDoesntHave('policy')
            ->where(function ($query): void {
                $query->whereNull('purchase_status')
                    ->orWhere('purchase_status', '!=', PurchaseStatus::CheckoutCompleted->value);
            })
            ->whereDoesntHave('lostReason')
            ->whereDoesntHave('recovery')
            ->whereDoesntHave('tasks', fn ($query) => $query->whereIn('status', ['open', 'in_progress', 'waiting']))
            ->limit(100)
            ->get()
            ->each(function (Quotation $quotation) use (&$created): void {
                $this->ensure($quotation, 'no_follow_up', [
                    'status' => RecoveryStatus::NewOpportunity,
                    'next_action' => 'No follow-up is stored. Contact the customer or close the opportunity.',
                ]);
                $created++;
            });

        Quotation::query()
            ->whereDoesntHave('recovery')
            ->whereNotIn('status', [QuoteStatus::Converted->value, QuoteStatus::Declined->value])
            ->whereDoesntHave('policy')
            ->with('latestVersion.options')
            ->limit(100)
            ->get()
            ->each(function (Quotation $quotation) use (&$created): void {
                $prices = $quotation->latestVersion?->options
                    ?->filter(fn ($option): bool => $option->outcome === InsurerOutcome::Quoted && is_numeric($option->total) && (float) $option->total > 0)
                    ->pluck('total')
                    ->map(fn (mixed $total): float => (float) $total)
                    ->sort()
                    ->values();

                if ($prices === null || $prices->count() < 2 || $prices->first() <= 0) {
                    return;
                }

                if ((($prices->get(1) - $prices->first()) / $prices->first()) <= 0.05) {
                    $this->ensure($quotation, 'competitive', [
                        'status' => RecoveryStatus::NewOpportunity,
                        'next_action' => 'A second recorded insurer price is within 5% of the lowest. The stored prices are not confirmed as still available.',
                    ]);
                    $created++;
                }
            });

        PricingRule::query()
            ->where('status', 'active')
            ->where('action', 'discount')
            ->where('approved_at', '>=', now()->subDays(90))
            ->each(function (PricingRule $rule): void {
                Quotation::query()
                    ->whereHas('product', fn ($query) => $query->where('code', $rule->product_code))
                    ->whereHas('lostReason', fn ($query) => $query->where('reason', LostReason::Price->value))
                    ->where('created_at', '<', $rule->approved_at ?? $rule->updated_at)
                    ->whereNotIn('status', [QuoteStatus::Converted->value])
                    ->whereDoesntHave('policy')
                    ->limit(50)
                    ->get()
                    ->each(function (Quotation $quotation) use ($rule): void {
                        $recovery = $this->ensure($quotation, 'scheme_discount', [
                            'status' => RecoveryStatus::RequoteRequired,
                            'requote_required' => true,
                            'requote_reason' => 'A scheme discount changed after this quotation. The stored insurer price is not treated as still available. Fresh insurer rating is required.',
                            'next_action' => 'Requote through the normal insurer workflow before discussing a price.',
                        ]);
                        $recovery->requote_required = true;
                        $recovery->requote_reason = 'Scheme discount "'.$rule->name.'" was activated after this quotation. Fresh insurer rating is required.';

                        if ($recovery->status === RecoveryStatus::NewOpportunity) {
                            $recovery->status = RecoveryStatus::RequoteRequired;
                        }

                        $recovery->save();
                    });
            });

        return $created;
    }

    public function assign(QuoteRecovery $recovery, User $assignee): QuoteRecovery
    {
        $recovery->assigned_user_id = $assignee->id;
        $recovery->status = RecoveryStatus::Assigned;
        $recovery->next_action = 'Assigned to '.$assignee->name.'.';
        $recovery->save();

        return $recovery;
    }

    public function contact(QuoteRecovery $recovery, User $user, string $note): QuoteRecovery
    {
        $recovery->status = RecoveryStatus::Contacted;
        $recovery->last_contact_at = now();
        $recovery->contact_note = $note;
        $recovery->next_action = 'Contact recorded.';
        $recovery->save();
        $recovery->quotation?->notes()->create([
            'user_id' => $user->id,
            'body' => $note,
        ]);

        return $recovery;
    }

    public function updateStatus(QuoteRecovery $recovery, RecoveryStatus $status): QuoteRecovery
    {
        if ($status === RecoveryStatus::Recovered) {
            return $this->markRecovered($recovery);
        }

        $recovery->status = $status;
        $recovery->save();

        return $recovery;
    }

    public function markRecovered(QuoteRecovery $recovery): QuoteRecovery
    {
        $quotation = $recovery->quotation;

        if (! $quotation instanceof Quotation || ! $this->sold($quotation)) {
            throw ValidationException::withMessages([
                'status' => 'This quotation has not been sold, so it cannot be marked recovered.',
            ]);
        }

        $recovery->status = RecoveryStatus::Recovered;
        $recovery->requote_required = false;
        $recovery->next_action = 'Recovered from a stored sale.';
        $recovery->save();

        return $recovery;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function ensure(Quotation $quotation, string $source, array $attributes): QuoteRecovery
    {
        $existing = QuoteRecovery::query()->where('quotation_id', $quotation->id)->first();

        if ($existing instanceof QuoteRecovery) {
            return $existing;
        }

        $estimate = $this->estimate();

        return QuoteRecovery::query()->create([
            'brand_id' => $quotation->brand_id ?: Context::get('brand_id'),
            'quotation_id' => $quotation->id,
            'source' => $source,
            'estimated_revenue' => $estimate['amount'],
            'estimate_basis' => $estimate['basis'],
            'requote_required' => (bool) ($attributes['requote_required'] ?? false),
            'requote_reason' => $attributes['requote_reason'] ?? null,
            ...$attributes,
        ]);
    }

    public function sold(Quotation $quotation): bool
    {
        return $quotation->status === QuoteStatus::Converted
            || $quotation->purchase_status === PurchaseStatus::CheckoutCompleted
            || $quotation->policy()->exists();
    }

    /**
     * @return array{amount: ?string, basis: string}
     */
    public function estimate(): array
    {
        $fees = InsurerQuoteSelection::query()
            ->whereNull('superseded_at')
            ->whereIn('quotation_id', Quotation::query()->where('status', QuoteStatus::Converted->value)->select('id'))
            ->get()
            ->map(fn (InsurerQuoteSelection $selection): ?string => Money::of(data_get($selection->snapshot, 'adjustment.broker_charge')))
            ->filter(fn (?string $amount): bool => $amount !== null && (float) $amount > 0)
            ->values();

        if ($fees->isEmpty()) {
            return [
                'amount' => null,
                'basis' => 'No positive broker fee is recorded on a sold quotation, so revenue is not estimated.',
            ];
        }

        $average = Money::of((float) Money::sum(...$fees->all()) / $fees->count());

        return [
            'amount' => $average,
            'basis' => 'Estimate. Average recorded broker fee on '.$fees->count().' sold quotation'.($fees->count() === 1 ? '' : 's').'. Commission is not included.',
        ];
    }
}
