<?php

namespace App\Services\Quotes;

use App\Enums\RecordStatus;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteOption;
use App\Models\Quotation;
use App\Models\UnderwriterContact;
use App\Models\UnderwriterResponse;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Services\Intelligence\UnderwriterMarketBrief;
use App\Services\Motor\PrivateCarWorkflow;
use App\Services\Underwriting\UnderwriterEmailDraft;
use App\Support\AllSportMarkets;
use App\Support\Money;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;

class QuotationSourcing
{
    public function __construct(
        private UnderwriterMarketBrief $brief,
        private PrivateCarWorkflow $workflow,
        private QuotedCustomerPrice $prices,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(Quotation $quotation, Authenticatable|User|null $viewer, bool $includeBrief = true, bool $includeEnquiries = true): array
    {
        $quotation->loadMissing(['latestVersion.options.insurer', 'externalMarketQuotes.recorder', 'product']);
        $user = $viewer instanceof User ? $viewer : null;
        $latestVersionId = $quotation->latestVersion?->id;
        $comparison = [];

        foreach ($quotation->latestVersion?->options ?? [] as $option) {
            if (! $option instanceof InsurerQuoteOption || ! OfferedMotorQuote::allows($option)) {
                continue;
            }

            $storedName = is_array($option->response_data) ? ($option->response_data['insurer_name'] ?? null) : null;
            $shown = $this->prices->display($option);
            $comparison[] = [
                'source' => 'Open GI',
                'manual' => false,
                'insurer' => trim((string) ($option->insurer?->name ?: $storedName)) ?: 'Insurer not recorded',
                'scheme' => trim(collect([
                    is_array($option->response_data) ? ($option->response_data['scheme'] ?? null) : null,
                    is_array($option->response_data) ? ($option->response_data['scheme_id'] ?? null) : null,
                ])->filter(fn (mixed $part): bool => filled($part))->implode(' / ')),
                'premium' => (float) ($shown['applied'] ? $shown['amount'] : $option->total),
                'insurer_premium' => $shown['applied'] ? $shown['original'] : null,
                'adjustment_label' => $shown['applied'] ? $shown['label'] : null,
                'excess' => $option->excess,
                'fees' => (float) $option->fees + (float) $option->broker_fee,
                'cover' => (string) ($option->cover_type ?? ''),
                'status' => 'Provider quoted',
                'select' => ['kind' => 'option', 'id' => $option->id],
            ];
        }

        foreach ($quotation->externalMarketQuotes as $quote) {
            $comparison[] = [
                'source' => $quote->sourceCompact(),
                'manual' => true,
                'insurer' => $quote->displayInsurer(),
                'premium' => (float) $quote->annual_premium,
                'excess' => $quote->total_excess ?? $quote->compulsory_excess,
                'fees' => null,
                'cover' => (string) ($quote->cover_type ?? ''),
                'status' => 'Agent recorded',
            ];
        }

        $submissions = $quotation->underwriterSubmissions()
            ->with(['organisation', 'contact', 'assignee', 'responses', 'documents.uploader', 'task', 'version', 'mailboxMessages'])
            ->latest()
            ->limit(20)
            ->get();
        $drafts = app(UnderwriterEmailDraft::class);

        foreach ($submissions as $submission) {
            $submission->setRelation('quotation', $quotation);

            if ($includeEnquiries) {
                $drafts->refresh($submission);
            }
        }

        $quotation->loadMissing('brand');

        if (app(AllSportMarkets::class)->applies($quotation)) {
            $excluded = array_map(strtolower(...), config('underwriters.all_sport.excluded', []));
            $submissions = $submissions->reject(function ($submission) use ($excluded): bool {
                return in_array(strtolower((string) $submission->organisation?->name), $excluded, true);
            })->values();
        }

        foreach ($submissions as $submission) {
            $responses = $submission->responses;

            if ($responses->isEmpty()) {
                if ($submission->submitted_on === null) {
                    continue;
                }

                $comparison[] = [
                    'source' => 'Direct',
                    'manual' => true,
                    'insurer' => (string) $submission->organisation?->name,
                    'premium' => null,
                    'excess' => null,
                    'fees' => null,
                    'cover' => '',
                    'status' => $submission->status->value === 'awaiting_response' ? 'Awaiting response' : $submission->status->label(),
                    'select' => null,
                ];

                continue;
            }

            foreach ($responses as $response) {
                if (! $response instanceof UnderwriterResponse) {
                    continue;
                }

                $priced = is_numeric($response->premium);
                $quoted = in_array($response->status->value, ['quoted', 'accepted'], true);
                $status = match ($response->status->value) {
                    'declined' => 'Declined',
                    'referred' => 'Referred',
                    'information_requested' => 'More information requested',
                    'quoted', 'accepted' => 'Quoted',
                    default => $response->status->label(),
                };

                $comparison[] = [
                    'source' => 'Direct',
                    'manual' => true,
                    'insurer' => (string) ($response->insurer_name ?: $submission->organisation?->name),
                    'premium' => $priced ? (float) $response->premium : null,
                    'excess' => $response->total_excess ?? $response->compulsory_excess,
                    'fees' => $priced ? (float) $response->insurer_fee + (float) $response->broker_fee : null,
                    'cover' => (string) ($response->cover_type ?? ''),
                    'status' => $status,
                    'price_note' => $this->priceNote($response),
                    'select' => $priced && $quoted ? ['kind' => 'direct', 'id' => $submission->id, 'response' => $response->id] : null,
                ];
            }
        }

        $sort = request()->string('compare')->toString();

        if ($sort === 'premium') {
            usort($comparison, function (array $left, array $right): int {
                if ($left['premium'] === null) {
                    return 1;
                }

                if ($right['premium'] === null) {
                    return -1;
                }

                return $left['premium'] <=> $right['premium'];
            });
        }

        $contacts = $includeEnquiries
            ? UnderwriterContact::query()
                ->with('organisation')
                ->where('status', RecordStatus::Active)
                ->whereHas('organisation', fn ($query) => $query->where('status', RecordStatus::Active)->whereHas('products', fn ($products) => $products->where('code', 'private_car')))
                ->orderBy('name')
                ->get()
            : collect();

        return [
            'comparison' => $comparison,
            'external' => $quotation->externalMarketQuotes,
            'latest_version_id' => $latestVersionId,
            'submissions' => $submissions,
            'contacts' => $contacts,
            'suggestions' => $includeEnquiries ? UnderwriterSubmission::query()
                ->where('brand_id', $quotation->brand_id)
                ->whereNotNull('recipient_email')
                ->with('organisation:id,name')
                ->latest()
                ->limit(40)
                ->get()
                ->groupBy(fn (UnderwriterSubmission $submission): string => (string) $submission->organisation?->name)
                ->map(fn ($group) => $group->pluck('recipient_email')->filter()->unique()->values()->all())
                ->all() : [],
            'quote_emails' => $includeEnquiries ? $this->quoteEmails($quotation) : [],
            'panel' => $this->workflow->usesUnderwriterPanel($quotation),
            'brief' => $includeBrief
                ? Cache::remember(
                    'quotation-brief.v2.'.$quotation->brand_id.'.'.$quotation->id.'.'.($latestVersionId ?? 'none').'.'.($user?->id ?? 'guest'),
                    now()->addMinutes(10),
                    fn (): array => $this->brief->forQuotation($quotation, $user),
                )
                : [],
            'tasks' => $includeEnquiries
                ? $quotation->tasks()->with('assignee')->whereNotIn('status', ['completed', 'cancelled'])->orderBy('due_at')->limit(8)->get()
                : collect(),
        ];
    }

    private function priceNote(UnderwriterResponse $response): ?string
    {
        if ($response->mailbox_message_id === null || ! is_numeric($response->premium)) {
            return null;
        }

        $parts = ['Insurer premium '.Money::format((string) $response->premium)];

        if ($response->ipt !== null) {
            $parts[] = ($response->ipt_included ? 'IPT included ' : 'IPT ').Money::format((string) $response->ipt);
        }

        if ($response->insurer_fee !== null) {
            $parts[] = 'Insurer fee '.Money::format((string) $response->insurer_fee);
        }

        $facing = $response->insurerTotal();

        if ($facing !== null) {
            $parts[] = 'Customer-facing '.Money::format($facing);
        }

        return implode('. ', $parts).'.';
    }

    /**
     * @return array<string, list<string>>
     */
    private function quoteEmails(Quotation $quotation): array
    {
        $markets = app(AllSportMarkets::class);
        $grouped = [];
        $entries = InsurerMatrixEntry::query()
            ->where('brand_id', $quotation->brand_id)
            ->where('product_code', $quotation->product?->code)
            ->with(['quoteRecipients' => fn ($query) => $query->where('status', RecordStatus::Active)])
            ->get();

        foreach ($entries as $entry) {
            $emails = [];

            foreach ($entry->quoteRecipients as $recipient) {
                $email = trim((string) $recipient->email);

                if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                    $emails[] = $email;
                }
            }

            preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $entry->contact_emails, $matches);

            foreach ($matches[0] as $email) {
                $emails[] = $email;
            }

            $emails = array_values(array_unique($emails));

            if ($emails === []) {
                continue;
            }

            foreach ([$entry->insurer_label, $entry->name, $entry->displayName()] as $name) {
                $market = $markets->resolve((string) $name);

                if ($market === null) {
                    continue;
                }

                $grouped[$market] = array_values(array_unique([...($grouped[$market] ?? []), ...$emails]));
            }
        }

        return $grouped;
    }
}
