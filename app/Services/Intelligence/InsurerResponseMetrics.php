<?php

namespace App\Services\Intelligence;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Models\InsurancePolicy;
use App\Models\InsurerQuoteOption;
use App\Models\Quotation;
use App\Models\QuoteVersion;

/**
 * Counts insurer outcomes that came from a UAT or production provider response.
 * Fixtures, mocks and manual quotations are excluded.
 */
class InsurerResponseMetrics
{
    /**
     * @return array{responses: int, by_outcome: array<string, int>, decline_reasons: list<array{reason: string, total: int}>, declines_without_reason: int}
     */
    public function summarise(): array
    {
        $genuine = InsurerQuoteOption::query()
            ->whereIn('result_source', ['uat', 'production'])
            ->whereHas('quoteVersion.quotation');
        $counts = (clone $genuine)
            ->selectRaw('count(*) as responses')
            ->selectRaw('sum(case when result_source = ? then 1 else 0 end) as genuine_uat', ['uat'])
            ->selectRaw('sum(case when result_source = ? then 1 else 0 end) as genuine_production', ['production'])
            ->selectRaw('sum(case when outcome = ? then 1 else 0 end) as referrals', [InsurerOutcome::Referred->value])
            ->selectRaw('sum(case when outcome = ? then 1 else 0 end) as declines', [InsurerOutcome::Declined->value])
            ->selectRaw('sum(case when outcome in (?, ?, ?) then 1 else 0 end) as technical_errors', [
                InsurerOutcome::TechnicalError->value,
                InsurerOutcome::Timeout->value,
                InsurerOutcome::ValidationError->value,
            ])
            ->selectRaw('sum(case when outcome = ? and (reason_text is null or reason_text = ?) then 1 else 0 end) as declines_without_reason', [InsurerOutcome::Declined->value, ''])
            ->first();
        $byOutcome = [];

        foreach ((clone $genuine)->toBase()->selectRaw('outcome, count(*) as total')->groupBy('outcome')->pluck('total', 'outcome') as $outcome => $total) {
            $case = $outcome instanceof InsurerOutcome ? $outcome : InsurerOutcome::tryFrom((string) $outcome);

            if ($case instanceof InsurerOutcome && (int) $total > 0) {
                $byOutcome[$case->label()] = (int) $total;
            }
        }

        $declineReasons = (clone $genuine)
            ->where('outcome', InsurerOutcome::Declined->value)
            ->whereNotNull('reason_text')
            ->where('reason_text', '!=', '')
            ->selectRaw('reason_text, count(*) as total')
            ->groupBy('reason_text')
            ->orderByDesc('total')
            ->get()
            ->map(fn (InsurerQuoteOption $option): array => [
                'reason' => (string) $option->getAttribute('reason_text'),
                'total' => (int) $option->getAttribute('total'),
            ])
            ->all();
        $genuineIds = (clone $genuine)->distinct()->pluck('quote_version_id');

        return [
            'responses' => (int) ($counts->responses ?? 0),
            'genuine_uat' => (int) ($counts->genuine_uat ?? 0),
            'genuine_production' => (int) ($counts->genuine_production ?? 0),
            'referrals' => (int) ($counts->referrals ?? 0),
            'declines' => (int) ($counts->declines ?? 0),
            'technical_errors' => (int) ($counts->technical_errors ?? 0),
            'requotes' => QuoteVersion::query()->whereIn('id', $genuineIds)->where('version_number', '>', 1)->count(),
            'accepted_quotations' => Quotation::query()
                ->where('status', QuoteStatus::Accepted)
                ->whereHas('versions.options', fn ($query) => $query->whereIn('result_source', ['uat', 'production']))
                ->count(),
            'issued_policies' => InsurancePolicy::query()->count(),
            'excluded_results' => InsurerQuoteOption::query()->whereIn('result_source', ['fixture', 'mock'])->count(),
            'by_outcome' => $byOutcome,
            'decline_reasons' => $declineReasons,
            'declines_without_reason' => (int) ($counts->declines_without_reason ?? 0),
        ];
    }
}
