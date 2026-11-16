<?php

namespace App\Services\Intelligence;

use App\Models\HistoricalMarketResponse;
use App\Models\Quotation;
use App\Services\Motor\MotorRiskProfile;
use App\Support\Money;
use Illuminate\Support\Collection;

class VerifiedUnderwriterStatistics
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: list<array<string, mixed>>, compared: int, excluded_samples: int, truncated: bool}
     */
    public function summarise(array $filters = []): array
    {
        $excluded = HistoricalMarketResponse::query()->where('include_in_intelligence', false)->count();
        $responses = HistoricalMarketResponse::query()
            ->where('include_in_intelligence', true)
            ->where('confirmation', 'verified')
            ->with(['quote', 'email'])
            ->limit(1000)
            ->get();
        $truncated = $responses->count() === 1000;
        $matched = $responses->filter(fn (HistoricalMarketResponse $response): bool => $this->matches($response, $filters));

        $rows = $matched
            ->groupBy(fn (HistoricalMarketResponse $response): string => ($response->insurer_name ?: 'Not recorded').'|'.($response->underwriter_name ?: 'Not recorded'))
            ->map(fn (Collection $group): array => $this->row($group))
            ->sortByDesc('quotations_returned')
            ->values()
            ->all();

        return [
            'rows' => $rows,
            'compared' => $matched->count(),
            'excluded_samples' => $excluded,
            'truncated' => $truncated,
        ];
    }

    /**
     * @return array{sufficient: bool, message: string, rows: list<array<string, mixed>>}
     */
    public function forQuotation(Quotation $quotation): array
    {
        $proposal = $quotation->latestVersion?->proposal_data ?? [];

        if (($proposal['sample_record'] ?? false) === true) {
            return [
                'sufficient' => false,
                'message' => 'This quotation is a demonstration record. It is excluded from underwriter intelligence.',
                'rows' => [],
            ];
        }

        $values = MotorRiskProfile::fromProposal('private_car', $proposal)->values;
        $profession = $values['sporting_profession'] ?? null;

        if (! is_string($profession) || trim($profession) === '') {
            return [
                'sufficient' => false,
                'message' => 'The sporting profession is not recorded, so a comparable historical set cannot be chosen. No underwriter is suggested.',
                'rows' => [],
            ];
        }

        $filters = [
            'product' => 'private_car',
            'sporting_profession' => $profession,
        ];
        $vehicle = $values['vehicle_type'] ?? null;

        if (is_string($vehicle) && $vehicle !== '') {
            $filters['vehicle_type'] = $vehicle;
        }

        $summary = $this->summarise($filters);
        $minimum = (int) config('eolas_ai.minimum_comparable_quotes');
        $eligible = array_values(array_filter(
            $summary['rows'],
            fn (array $row): bool => $row['quotations_returned'] >= $minimum && $row['average_premium'] !== null,
        ));

        if ($eligible === []) {
            return [
                'sufficient' => false,
                'message' => 'There are '.$summary['compared'].' verified comparable replies and none reach '.$minimum.' returned quotations. No underwriter is suggested. Historical prices are not current quotations.',
                'rows' => $summary['rows'],
            ];
        }

        $parts = array_map(function (array $row): string {
            return $row['insurer'].' returned '.$row['quotations_returned'].' quotations from '.$row['responses'].' replies, with an average premium of '.money($row['average_premium']).' across records dated '.$row['earliest'].' to '.$row['latest'].'.';
        }, array_slice($eligible, 0, 3));

        return [
            'sufficient' => true,
            'message' => 'Based on verified historical replies for '.$profession.', '.implode(' ', $parts).' These figures are historical evidence, not a current quotation. Current appetite still has to be checked before an approach.',
            'rows' => $eligible,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function matches(HistoricalMarketResponse $response, array $filters): bool
    {
        $quote = $response->quote;
        $risk = $quote?->risk ?? [];
        $quotedOn = $response->quoted_on?->toDateString();

        if (($filters['product'] ?? null) && ($quote?->product_code !== $filters['product'])) {
            return false;
        }

        foreach ([
            'sporting_profession' => 'sporting_profession',
            'vehicle_type' => 'vehicle_type',
            'cover_type' => 'cover_type',
            'location' => 'location',
        ] as $filter => $riskKey) {
            if (! empty($filters[$filter]) && ($risk[$riskKey] ?? null) !== $filters[$filter]) {
                return false;
            }
        }

        if (! empty($filters['insurer']) && $response->insurer_name !== $filters['insurer']) {
            return false;
        }

        if (! empty($filters['underwriter']) && $response->underwriter_name !== $filters['underwriter']) {
            return false;
        }

        if (! empty($filters['from']) && ($quotedOn === null || $quotedOn < $filters['from'])) {
            return false;
        }

        if (! empty($filters['to']) && ($quotedOn === null || $quotedOn > $filters['to'])) {
            return false;
        }

        return true;
    }

    /**
     * @param  Collection<int, HistoricalMarketResponse>  $group
     * @return array<string, mixed>
     */
    private function row(Collection $group): array
    {
        $quoted = $group->filter(fn (HistoricalMarketResponse $response): bool => in_array($response->outcome, ['quoted', 'revised'], true) && $response->premium !== null);
        $premiums = $quoted->pluck('premium')->map(fn ($premium): string => (string) $premium)->sort()->values();
        $first = $group->first();
        $dates = $group->pluck('quoted_on')->filter()->sortBy(fn ($date) => $date->timestamp)->values();

        return [
            'insurer' => $first?->insurer_name ?: 'Not recorded',
            'underwriter' => $first?->underwriter_name ?: 'Not recorded',
            'responses' => $group->count(),
            'quotations_returned' => $quoted->count(),
            'referrals' => $group->where('outcome', 'referred')->count(),
            'declines' => $group->where('outcome', 'declined')->count(),
            'placed' => $group->filter(fn (HistoricalMarketResponse $response): bool => $response->quote?->placement_outcome === 'placed')->unique('historical_market_quote_id')->count(),
            'average_premium' => $premiums->isEmpty() ? null : Money::of($premiums->map(fn (string $premium): float => (float) $premium)->avg()),
            'median_premium' => $this->median($premiums->all()),
            'lowest_premium' => $premiums->isEmpty() ? null : Money::of($premiums->first()),
            'highest_premium' => $premiums->isEmpty() ? null : Money::of($premiums->last()),
            'average_response_days' => $this->responseDays($group),
            'earliest' => $dates->isEmpty() ? 'Not recorded' : $dates->first()->format('d/m/Y'),
            'latest' => $dates->isEmpty() ? 'Not recorded' : $dates->last()->format('d/m/Y'),
            'evidence' => $group->pluck('imported_email_id')->filter()->values()->all(),
        ];
    }

    /**
     * @param  list<string>  $premiums
     */
    private function median(array $premiums): ?string
    {
        $count = count($premiums);

        if ($count === 0) {
            return null;
        }

        $middle = intdiv($count, 2);

        if ($count % 2 === 1) {
            return Money::of($premiums[$middle]);
        }

        return Money::of(((float) $premiums[$middle - 1] + (float) $premiums[$middle]) / 2);
    }

    /**
     * @param  Collection<int, HistoricalMarketResponse>  $group
     */
    private function responseDays(Collection $group): ?int
    {
        $days = $group->map(function (HistoricalMarketResponse $response): ?int {
            $email = $response->email;

            if ($email?->sent_at === null || $email->thread_id === null) {
                return null;
            }

            $request = $email->newQuery()
                ->where('thread_id', $email->thread_id)
                ->where('direction', 'outbound')
                ->whereNotNull('sent_at')
                ->orderBy('sent_at')
                ->first();

            if ($request === null || $request->sent_at === null || $request->sent_at->greaterThan($email->sent_at)) {
                return null;
            }

            return (int) $request->sent_at->diffInDays($email->sent_at);
        })->filter(fn ($days): bool => $days !== null);

        if ($days->isEmpty()) {
            return null;
        }

        return (int) round($days->avg());
    }
}
