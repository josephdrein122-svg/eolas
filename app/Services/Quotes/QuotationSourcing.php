<?php

namespace App\Services\Quotes;

use App\Enums\RecordStatus;
use App\Models\InsurerQuoteOption;
use App\Models\Quotation;
use App\Models\UnderwriterContact;
use App\Models\User;
use App\Services\Intelligence\UnderwriterMarketBrief;
use App\Services\Motor\PrivateCarWorkflow;
use Illuminate\Contracts\Auth\Authenticatable;

class QuotationSourcing
{
    public function __construct(
        private UnderwriterMarketBrief $brief,
        private PrivateCarWorkflow $workflow,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(Quotation $quotation, Authenticatable|User|null $viewer): array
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
            $comparison[] = [
                'source' => 'Open GI',
                'manual' => false,
                'insurer' => trim((string) ($option->insurer?->name ?: $storedName)) ?: 'Insurer not recorded',
                'premium' => (float) $option->total,
                'excess' => $option->excess,
                'fees' => (float) $option->fees + (float) $option->broker_fee,
                'cover' => (string) ($option->cover_type ?? ''),
                'status' => 'Provider quoted',
            ];
        }

        foreach ($quotation->externalMarketQuotes as $quote) {
            $comparison[] = [
                'source' => $quote->sourceLabel(),
                'manual' => true,
                'insurer' => $quote->insurer_name,
                'premium' => (float) $quote->annual_premium,
                'excess' => $quote->total_excess ?? $quote->compulsory_excess,
                'fees' => null,
                'cover' => (string) ($quote->cover_type ?? ''),
                'status' => 'Agent recorded',
            ];
        }

        $submissions = $quotation->underwriterSubmissions()
            ->with(['organisation', 'contact', 'assignee', 'responses', 'documents.uploader', 'task', 'version'])
            ->latest()
            ->limit(20)
            ->get();

        foreach ($submissions as $submission) {
            $response = $submission->responses->last();

            if ($response === null || ! is_numeric($response->premium)) {
                continue;
            }

            $comparison[] = [
                'source' => 'Direct underwriter',
                'manual' => true,
                'insurer' => (string) ($response->insurer_name ?: $submission->organisation?->name),
                'premium' => (float) $response->premium,
                'excess' => $response->total_excess ?? $response->compulsory_excess,
                'fees' => (float) $response->insurer_fee + (float) $response->broker_fee,
                'cover' => (string) ($response->cover_type ?? ''),
                'status' => 'Confirmed from correspondence',
            ];
        }

        $sort = request()->string('compare')->toString();

        if ($sort === 'premium') {
            usort($comparison, fn (array $left, array $right): int => $left['premium'] <=> $right['premium']);
        }

        $contacts = UnderwriterContact::query()
            ->with('organisation')
            ->where('status', RecordStatus::Active)
            ->whereHas('organisation', fn ($query) => $query->where('status', RecordStatus::Active)->whereHas('products', fn ($products) => $products->where('code', 'private_car')))
            ->orderBy('name')
            ->get();

        return [
            'comparison' => $comparison,
            'external' => $quotation->externalMarketQuotes,
            'latest_version_id' => $latestVersionId,
            'submissions' => $submissions,
            'contacts' => $contacts,
            'panel' => $this->workflow->usesUnderwriterPanel($quotation),
            'brief' => $this->brief->forQuotation($quotation, $user),
            'tasks' => $quotation->tasks()->with('assignee')->whereNotIn('status', ['completed', 'cancelled'])->orderBy('due_at')->limit(8)->get(),
        ];
    }
}
