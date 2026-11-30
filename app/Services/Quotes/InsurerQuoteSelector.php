<?php

namespace App\Services\Quotes;

use App\Enums\ESignPackStatus;
use App\Enums\PurchaseStatus;
use App\Enums\QuoteWorkflowState;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\ESignPack;
use App\Models\InsurerQuoteConfirmation;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\MotorQuoteAttempt;
use App\Models\Quotation;
use App\Models\UnderwriterResponse;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Services\Sales\DiscountApprovalService;
use App\Services\Sales\SalesAuthorityResolver;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InsurerQuoteSelector
{
    public function __construct(
        private ActivityRecorder $activity,
        private QuotedCustomerPrice $prices,
        private SalesAuthorityResolver $authority,
        private DiscountApprovalService $approvals,
    ) {}

    public function select(Quotation $quotation, InsurerQuoteOption $option, User $user): InsurerQuoteSelection
    {
        $version = $quotation->latestVersion;
        if ($version === null || $option->quote_version_id !== $version->id) {
            throw ValidationException::withMessages([
                'option' => 'Select a quotation from the current rating.',
            ]);
        }

        $latestAttemptId = MotorQuoteAttempt::query()
            ->where('quotation_id', $quotation->id)
            ->orderByDesc('attempt_number')
            ->value('id');
        $response = is_array($option->response_data) ? $option->response_data : [];
        if (is_string($latestAttemptId) && ($response['attempt_id'] ?? null) !== $latestAttemptId) {
            throw ValidationException::withMessages([
                'option' => 'Select a quotation from the current rating.',
            ]);
        }

        if (! OfferedMotorQuote::allows($option)) {
            throw ValidationException::withMessages([
                'option' => 'This response cannot be selected as a customer quotation.',
            ]);
        }

        $quotation->loadMissing('product', 'brand');
        $profile = $this->authority->for($user, (string) $quotation->brand_id);
        $product = (string) $quotation->product?->code;

        if ($profile->configured && (! $profile->authoriseQuotes || ! $profile->sells($product))) {
            throw ValidationException::withMessages([
                'option' => 'You are not authorised to offer this quotation to the customer.',
            ]);
        }

        $shown = $this->prices->display($option);

        if (($shown['excluded'] ?? false) === true) {
            throw ValidationException::withMessages([
                'option' => 'This scheme is excluded by a brokerage rule. It is not an insurer decline.',
            ]);
        }

        if (($shown['price']['selection_blocked'] ?? false) === true) {
            throw ValidationException::withMessages([
                'option' => 'This offer needs a manager referral before it can be selected.',
            ]);
        }
        $customerTotal = $shown['applied'] ? $shown['amount'] : (Money::of($option->total) ?? (string) $option->total);

        return DB::transaction(function () use ($quotation, $option, $user, $response, $version, $shown, $customerTotal): InsurerQuoteSelection {
            $current = InsurerQuoteSelection::query()
                ->where('quotation_id', $quotation->id)
                ->whereNull('superseded_at')
                ->first();

            if ($current?->insurer_quote_option_id === $option->id) {
                return $current;
            }

            $changed = $current !== null;
            $current?->update(['superseded_at' => now()]);

            $snapshot = [
                'option_id' => $option->id,
                'attempt_id' => $response['attempt_id'] ?? null,
                'attempt_number' => $response['attempt_number'] ?? null,
                'version_id' => $version->id,
                'version_number' => $version->version_number,
                'insurer_name' => is_string($response['insurer_name'] ?? null) ? $response['insurer_name'] : 'Insurer',
                'scheme' => $response['scheme'] ?? null,
                'scheme_id' => $response['scheme_id'] ?? null,
                'quote_reference' => $option->external_reference ?: ($response['quote_reference'] ?? null),
                'sequence' => $response['sequence'] ?? null,
                'total' => (string) $option->total,
                'customer_total' => $customerTotal,
                'adjustment' => [
                    'applied' => $shown['applied'],
                    'label' => $shown['label'],
                    'amount' => $shown['price']['adjustment_amount'] ?? '0.00',
                    'funding_source' => $shown['price']['funding_source'] ?? null,
                    'rule_id' => $shown['price']['rule_id'] ?? null,
                    'rule_updated_at' => $shown['price']['rule_updated_at'] ?? null,
                    'insurer_premium' => (string) $option->total,
                    'ipt' => $option->ipt,
                    'insurer_fees' => $option->fees,
                    'broker_charge' => $shown['price']['broker_charge'] ?? '0.00',
                    'commission_discount' => $shown['price']['commission_discount'] ?? '0.00',
                    'customer_total' => $customerTotal,
                ],
                'gross_premium' => $option->gross_premium,
                'ipt' => $option->ipt,
                'fees' => $option->fees,
                'broker_fee' => $option->broker_fee,
                'excess' => $option->excess,
                'compulsory_excess' => $option->compulsory_excess,
                'voluntary_excess' => $option->voluntary_excess,
                'pre_ipt_premium' => $response['pre_ipt_premium'] ?? null,
                'currency' => $option->currency,
                'outcome' => $option->outcome?->value,
                'captured_at' => now()->toIso8601String(),
            ];

            $selection = InsurerQuoteSelection::query()->create([
                'brand_id' => $quotation->brand_id,
                'quotation_id' => $quotation->id,
                'quote_version_id' => $version->id,
                'insurer_quote_option_id' => $option->id,
                'insurer_name' => $snapshot['insurer_name'],
                'annual_premium' => $customerTotal,
                'excess' => $option->excess,
                'snapshot' => $snapshot,
                'selected_by' => $user->id,
                'selected_at' => now(),
            ]);

            $quotation->update([
                'workflow_state' => QuoteWorkflowState::QuoteSelected,
            ]);

            $this->activity->record(
                $quotation,
                $changed ? 'quote.insurer_selection_changed' : 'quote.insurer_selected',
                $changed
                    ? 'Selected insurer changed to '.$snapshot['insurer_name'].'. Cover was not bound.'
                    : $snapshot['insurer_name'].' was selected. Cover was not bound.',
                $quotation->customer_id,
                [
                    'selection_id' => $selection->id,
                    'option_id' => $option->id,
                    'quote_reference' => $snapshot['quote_reference'],
                    'sequence' => $snapshot['sequence'],
                    'annual_premium' => $customerTotal,
                    'insurer_premium' => (string) $option->total,
                    'adjustment_label' => $shown['label'],
                    'provider_called' => false,
                ],
            );

            $this->approvals->releaseOtherOptions($quotation, $option, $user);

            return $selection;
        });
    }

    public function recalculate(Quotation $quotation, User $user): InsurerQuoteSelection
    {
        $selection = InsurerQuoteSelection::query()
            ->where('quotation_id', $quotation->id)
            ->whereNull('superseded_at')
            ->first();
        $option = $selection?->option;

        if (! $selection instanceof InsurerQuoteSelection || ! $option instanceof InsurerQuoteOption) {
            throw ValidationException::withMessages([
                'option' => 'Select an insurer quotation before recalculating its customer price.',
            ]);
        }

        $signed = ESignPack::query()
            ->where('quotation_id', $quotation->id)
            ->where('status', ESignPackStatus::Signed)
            ->exists();
        $confirmed = InsurerQuoteConfirmation::query()->where('quotation_id', $quotation->id)->exists();
        $purchased = $quotation->purchase_status === PurchaseStatus::CheckoutCompleted || filled($quotation->purchased_broker_reference);

        if ($signed || $confirmed || $purchased) {
            throw ValidationException::withMessages([
                'option' => 'This quotation has been accepted or purchased. Its price is unchanged.',
            ]);
        }

        $shown = $this->prices->display($option);
        $customerTotal = $shown['applied'] ? $shown['amount'] : (Money::of($option->total) ?? (string) $option->total);
        $previous = $selection->snapshot ?? [];
        $history = is_array($previous['price_history'] ?? null) ? $previous['price_history'] : [];
        $history[] = [
            'annual_premium' => (string) $selection->annual_premium,
            'adjustment' => $previous['adjustment'] ?? null,
            'replaced_at' => now()->toIso8601String(),
        ];
        $previous['price_history'] = array_slice($history, -20);
        $previous['customer_total'] = $customerTotal;
        $previous['total'] = (string) $option->total;
        $previous['adjustment'] = [
            'applied' => $shown['applied'],
            'label' => $shown['label'],
            'amount' => $shown['price']['adjustment_amount'] ?? '0.00',
            'funding_source' => $shown['price']['funding_source'] ?? null,
            'rule_id' => $shown['price']['rule_id'] ?? null,
            'rule_updated_at' => $shown['price']['rule_updated_at'] ?? null,
            'insurer_premium' => (string) $option->total,
            'ipt' => $option->ipt,
            'insurer_fees' => $option->fees,
            'broker_charge' => $shown['price']['broker_charge'] ?? '0.00',
            'commission_discount' => $shown['price']['commission_discount'] ?? '0.00',
            'customer_total' => $customerTotal,
        ];

        $selection->update([
            'annual_premium' => $customerTotal,
            'snapshot' => $previous,
        ]);

        $this->activity->record(
            $quotation,
            'quote.customer_price_recalculated',
            'The customer price was recalculated. The insurer premium was not changed and cover was not bound.',
            $quotation->customer_id,
            [
                'selection_id' => $selection->id,
                'option_id' => $option->id,
                'previous_premium' => $history[array_key_last($history)]['annual_premium'],
                'customer_total' => $customerTotal,
                'insurer_premium' => (string) $option->total,
                'adjustment_label' => $shown['label'],
                'provider_called' => false,
            ],
        );

        return $selection->fresh();
    }

    public function selectDirect(Quotation $quotation, UnderwriterResponse $response, User $user): InsurerQuoteSelection
    {
        $response->loadMissing('submission.organisation');
        $submission = $response->submission;
        $version = $quotation->latestVersion;

        if ($submission === null || $submission->quotation_id !== $quotation->id || $version === null) {
            throw ValidationException::withMessages([
                'submission' => 'Record a quoted price before selecting this insurer.',
            ]);
        }

        if (! in_array($response->status, [UnderwriterSubmissionStatus::Quoted, UnderwriterSubmissionStatus::Accepted], true) || ! is_numeric($response->premium)) {
            throw ValidationException::withMessages([
                'submission' => 'Record a quoted price before selecting this insurer.',
            ]);
        }

        return DB::transaction(function () use ($quotation, $response, $submission, $user, $version): InsurerQuoteSelection {
            $current = InsurerQuoteSelection::query()
                ->where('quotation_id', $quotation->id)
                ->whereNull('superseded_at')
                ->first();

            $currentSnapshot = is_array($current?->snapshot) ? $current->snapshot : [];

            if ($current instanceof InsurerQuoteSelection && ($currentSnapshot['response_id'] ?? null) === $response->id) {
                return $current;
            }

            $changed = $current !== null;
            $current?->update(['superseded_at' => now()]);
            $name = trim((string) ($response->insurer_name ?: $submission->organisation?->name)) ?: 'Insurer';
            $snapshot = [
                'source' => 'direct',
                'response_id' => $response->id,
                'submission_id' => $submission->id,
                'version_id' => $version->id,
                'version_number' => $version->version_number,
                'insurer_name' => $name,
                'scheme' => 'Direct underwriter',
                'quote_reference' => $response->underwriter_reference,
                'total' => (string) $response->premium,
                'excess' => $response->total_excess,
                'compulsory_excess' => $response->compulsory_excess,
                'voluntary_excess' => $response->voluntary_excess,
                'currency' => 'GBP',
                'captured_at' => now()->toIso8601String(),
                'provider_called' => false,
            ];

            $selection = InsurerQuoteSelection::query()->create([
                'brand_id' => $quotation->brand_id,
                'quotation_id' => $quotation->id,
                'quote_version_id' => $version->id,
                'insurer_quote_option_id' => null,
                'insurer_name' => $name,
                'annual_premium' => $response->premium,
                'excess' => $response->total_excess,
                'snapshot' => $snapshot,
                'selected_by' => $user->id,
                'selected_at' => now(),
            ]);

            $quotation->update([
                'workflow_state' => QuoteWorkflowState::QuoteSelected,
            ]);

            $this->activity->record(
                $quotation,
                $changed ? 'quote.insurer_selection_changed' : 'quote.insurer_selected',
                $changed
                    ? 'Selected insurer changed to '.$name.' from the recorded underwriter reply. Cover was not bound.'
                    : $name.' was selected from the recorded underwriter reply. Cover was not bound.',
                $quotation->customer_id,
                [
                    'selection_id' => $selection->id,
                    'response_id' => $response->id,
                    'annual_premium' => (string) $response->premium,
                    'provider_called' => false,
                ],
            );

            return $selection;
        });
    }

    public function clear(Quotation $quotation): void
    {
        DB::transaction(function () use ($quotation): void {
            $current = InsurerQuoteSelection::query()
                ->where('quotation_id', $quotation->id)
                ->whereNull('superseded_at')
                ->first();

            if ($current === null) {
                return;
            }

            $current->update(['superseded_at' => now()]);
            $quotation->update([
                'workflow_state' => QuoteWorkflowState::Rated,
            ]);

            $this->activity->record(
                $quotation,
                'quote.insurer_selection_cleared',
                'The selected insurer quotation was cleared. Cover was not bound.',
                $quotation->customer_id,
                [
                    'selection_id' => $current->id,
                    'provider_called' => false,
                ],
            );
        });
    }
}
