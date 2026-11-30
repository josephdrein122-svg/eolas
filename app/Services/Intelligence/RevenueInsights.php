<?php

namespace App\Services\Intelligence;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Enums\RecoveryStatus;
use App\Models\Activity;
use App\Models\InsurerQuoteOption;
use App\Models\PricingRule;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuoteRecovery;
use App\Models\RevenueInsightState;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Context;

class RevenueInsights
{
    public function __construct(private RevenueReport $report) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function find(array $filters): array
    {
        $filters = $this->report->filters($filters);
        $states = RevenueInsightState::query()->pluck('status', 'fingerprint');
        $insights = array_values(array_filter([
            $this->conversionFalling($filters),
            $this->competitive($filters),
            $this->strongSchemes($filters),
            $this->awaitingFollowUp($filters),
            $this->pricing($filters),
            $this->lostRevenue(),
        ]));

        foreach ($insights as &$insight) {
            $insight['fingerprint'] = hash('sha256', implode('|', [
                (string) Context::get('brand_id'),
                $insight['kind'],
                $filters['from'],
                $filters['to'],
                (string) $insight['records'],
                $insight['title'],
            ]));
            $insight['state'] = $states[$insight['fingerprint']] ?? 'open';
        }

        return $insights;
    }

    /**
     * @param  array{from: string, to: string}  $filters
     * @return ?array<string, mixed>
     */
    private function conversionFalling(array $filters): ?array
    {
        $end = filled($filters['to']) ? CarbonImmutable::parse($filters['to']) : CarbonImmutable::now();
        $start = filled($filters['from']) ? CarbonImmutable::parse($filters['from']) : $end->subDays(30);
        $days = max(1, $start->diffInDays($end));
        $previousEnd = $start->subDay();
        $previousStart = $previousEnd->subDays($days);
        $current = $this->rate($filters, $start, $end);
        $previous = $this->rate([
            ...$filters,
            'from' => $previousStart->toDateString(),
            'to' => $previousEnd->toDateString(),
        ], $previousStart, $previousEnd);

        if ($current['completed'] < 5 || $previous['completed'] < 5) {
            return null;
        }

        $drop = $previous['rate'] - $current['rate'];

        if ($drop < 10) {
            return null;
        }

        return $this->insight(
            'conversion_falling',
            'Conversion is lower than the previous period',
            'Stored conversion is '.$current['rate'].'% for '.$this->span($start, $end).', against '.$previous['rate'].'% for '.$this->span($previousStart, $previousEnd).'.',
            'Sold quotations divided by quotations that are sold, declined, expired, or still open. Drafts with no outcome are excluded. A change is shown only when both periods have at least five outcomes and the rate has fallen by 10 points or more.',
            $current['completed'],
            'This compares stored outcomes. It does not say why a customer declined, and it is not a forecast.',
            $current['completed'] < 20 ? 'The sample is still small.' : null,
            $current['ids'],
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rate: float, completed: int, ids: list<string>}
     */
    private function rate(array $filters, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $query = $this->report->query([
            ...$filters,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
        ])->where('status', '!=', QuoteStatus::Draft->value);
        $sold = $this->report->sold(clone $query)->pluck('quotations.id');
        $completed = (clone $query)->count();

        return [
            'rate' => $completed > 0 ? round(($sold->count() / $completed) * 100, 1) : 0.0,
            'completed' => $completed,
            'ids' => $sold->take(25)->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return ?array<string, mixed>
     */
    private function competitive(array $filters): ?array
    {
        $ids = [];

        $this->report->query($filters)
            ->whereNotIn('quotations.id', $this->report->sold($this->report->query($filters))->select('quotations.id'))
            ->with('latestVersion.options')
            ->orderByDesc('quotations.created_at')
            ->limit(200)
            ->get()
            ->each(function (Quotation $quotation) use (&$ids): void {
                $prices = $quotation->latestVersion?->options
                    ?->filter(fn (InsurerQuoteOption $option): bool => $option->outcome === InsurerOutcome::Quoted && is_numeric($option->total) && (float) $option->total > 0)
                    ->pluck('total')
                    ->map(fn (mixed $total): float => (float) $total)
                    ->sort()
                    ->values();

                if ($prices === null || $prices->count() < 2) {
                    return;
                }

                $lowest = $prices->first();
                $next = $prices->get(1);

                if ($lowest > 0 && (($next - $lowest) / $lowest) <= 0.05) {
                    $ids[] = $quotation->id;
                }
            });

        if ($ids === []) {
            return null;
        }

        return $this->insight(
            'competitive_unsold',
            count($ids).' unsold quotations have a recorded price close to another recorded insurer price',
            'These quotations have at least two quoted insurer totals, and the second is within 5% of the lowest. None of them is stored as sold.',
            'The comparison uses insurer quote option totals on the latest quotation version. It is shown only when both amounts are numeric and greater than zero. Customer prices after a brokerage adjustment are not used here.',
            count($ids),
            'A close recorded price is not evidence that the customer was offered the other insurer, and the prices may have expired.',
            count($ids) < 5 ? 'Fewer than five quotations match, so this is a short list rather than a trend.' : null,
            array_slice($ids, 0, 25),
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return ?array<string, mixed>
     */
    private function strongSchemes(array $filters): ?array
    {
        $book = $this->rate($filters, CarbonImmutable::parse($filters['from'] !== '' ? $filters['from'] : '2000-01-01'), CarbonImmutable::parse($filters['to'] !== '' ? $filters['to'] : now()->toDateString()));
        $options = InsurerQuoteOption::query()
            ->with('quoteVersion:id,quotation_id')
            ->where('outcome', InsurerOutcome::Quoted)
            ->whereHas('quoteVersion', fn (Builder $query) => $query->whereIn('quotation_id', $this->report->query($filters)->select('quotations.id')))
            ->get(['id', 'quote_version_id', 'response_data']);
        $schemes = $options->groupBy(fn (InsurerQuoteOption $option): string => trim((string) data_get($option->response_data, 'scheme')));
        $lines = [];

        foreach ($schemes as $scheme => $rows) {
            if ($scheme === '' || $rows->count() < 5) {
                continue;
            }

            $quotationIds = $rows->map(fn (InsurerQuoteOption $option): ?string => $option->quoteVersion?->quotation_id)->filter()->unique();
            $sold = $this->report->sold(Quotation::query()->whereIn('quotations.id', $quotationIds))->count();
            $rate = $quotationIds->count() > 0 ? round(($sold / $quotationIds->count()) * 100, 1) : 0;

            if ($rate >= 40 && $rate >= ($book['rate'] + 10)) {
                $lines[] = $scheme.' converted '.$rate.'% of '.$quotationIds->count().' quotations that received its price';
            }
        }

        if ($lines === []) {
            return null;
        }

        return $this->insight(
            'strong_scheme',
            'Some insurer schemes have a stronger stored conversion',
            implode('. ', $lines).'.',
            'A scheme is included when at least five quoted options store that scheme code and the share of those quotations now sold is at least 40% and at least 10 points above the filtered book. Sold uses the same definition as the revenue report.',
            count($lines),
            'The scheme code is taken from the stored insurer response. Quotations were not matched as identical risks.',
            null,
            [],
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return ?array<string, mixed>
     */
    private function awaitingFollowUp(array $filters): ?array
    {
        $cutoff = now()->subDays(7);
        $ids = $this->report->query($filters)
            ->where('quotations.created_at', '<=', now()->subDay())
            ->whereNotIn('quotations.id', $this->report->sold($this->report->query($filters))->select('quotations.id'))
            ->whereDoesntHave('lostReason')
            ->whereDoesntHave('tasks', fn (Builder $query) => $query->whereIn('status', ['open', 'in_progress', 'waiting']))
            ->whereNotIn('status', [QuoteStatus::Declined->value, QuoteStatus::Expired->value, QuoteStatus::Draft->value])
            ->pluck('quotations.id');
        $recent = Activity::query()
            ->where('subject_type', Quotation::class)
            ->whereIn('subject_id', $ids)
            ->where('occurred_at', '>=', $cutoff)
            ->pluck('subject_id');
        $ids = $ids->reject(fn (string $id): bool => $recent->contains($id))->values();

        if ($ids->isEmpty()) {
            return null;
        }

        return $this->insight(
            'awaiting_follow_up',
            $ids->count().' open quotations have no recent contact or scheduled follow-up',
            'These quotations are not sold, have no lost reason, have no open task, and have no activity recorded in the last 7 days.',
            'Contact means an activity row for the quotation. A scheduled follow-up means an open, in-progress, or waiting task. An email draft is not treated as contact.',
            $ids->count(),
            'Activity is only as complete as the notes and events stored in Eòlas.',
            null,
            $ids->take(25)->all(),
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return ?array<string, mixed>
     */
    private function pricing(array $filters): ?array
    {
        $productCode = filled($filters['product']) ? Product::query()->find($filters['product'])?->code : null;
        $rules = PricingRule::query()
            ->where('status', 'active')
            ->where('action', 'discount')
            ->when($productCode, fn (Builder $query) => $query->where('product_code', $productCode))
            ->get(['id', 'name', 'product_code']);

        if ($rules->isEmpty()) {
            return null;
        }

        $lost = $this->report->query($filters)
            ->whereHas('lostReason', fn (Builder $query) => $query->where('reason', 'price'))
            ->whereNotIn('quotations.id', $this->report->sold($this->report->query($filters))->select('quotations.id'))
            ->pluck('quotations.id');

        return $this->insight(
            'pricing_opportunity',
            $rules->count().' active scheme discounts are available to review',
            'Pricing Studio has '.$rules->count().' active discount rules'.($lost->isEmpty() ? '.' : ', and '.$lost->count().' unsold quotations are stored with a price objection.'),
            'The rules are active pricing rules whose action is discount. The quotations are those with a lost reason of price that are not sold. Applying a rule is a manager action in Pricing Studio. This insight does not change a price.',
            $rules->count(),
            'An active discount does not mean the old insurer price can be reopened, and it does not mean the customer would accept it.',
            null,
            $lost->take(25)->all(),
        );
    }

    /**
     * @return ?array<string, mixed>
     */
    private function lostRevenue(): ?array
    {
        $rows = QuoteRecovery::query()
            ->whereNotIn('status', [
                RecoveryStatus::Recovered->value,
                RecoveryStatus::NotRecoverable->value,
                RecoveryStatus::Closed->value,
            ])
            ->whereNotNull('estimated_revenue')
            ->get(['quotation_id', 'estimated_revenue']);

        if ($rows->isEmpty()) {
            return null;
        }

        $amount = Money::sum(...$rows->map(fn (QuoteRecovery $row): string => (string) $row->estimated_revenue)->all());

        return $this->insight(
            'lost_revenue',
            'Estimated brokerage revenue on open recovery opportunities is '.Money::format($amount),
            'This adds the estimated revenue stored on open Quote Recovery rows. It is an estimate, not money received.',
            'Each estimate uses the average recorded broker fee on sold quotations for this brokerage when one exists. Commission is not invented. Opportunities with no recorded basis are excluded rather than counted as zero.',
            $rows->count(),
            'The figure is not a forecast of sales and the original insurer prices are not treated as still available.',
            $rows->count() < 5 ? 'Fewer than five opportunities have an estimate.' : null,
            $rows->pluck('quotation_id')->take(25)->all(),
        );
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, mixed>
     */
    private function insight(string $kind, string $title, string $body, string $methodology, int $records, string $limitations, ?string $confidence, array $ids): array
    {
        return [
            'kind' => $kind,
            'title' => $title,
            'body' => $body,
            'methodology' => $methodology,
            'records' => $records,
            'limitations' => $limitations,
            'confidence' => $confidence,
            'quotation_ids' => $ids,
            'period' => '',
        ];
    }

    private function span(CarbonImmutable $start, CarbonImmutable $end): string
    {
        return $start->format('d/m/Y').' to '.$end->format('d/m/Y');
    }
}
