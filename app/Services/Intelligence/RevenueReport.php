<?php

namespace App\Services\Intelligence;

use App\Enums\PurchaseStatus;
use App\Enums\QuoteStatus;
use App\Enums\RecoveryStatus;
use App\Models\InsurerQuoteSelection;
use App\Models\PolicyTransaction;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuoteRecovery;
use App\Models\Team;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;

class RevenueReport
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summarise(array $filters, bool $commercial): array
    {
        $filters = $this->filters($filters);
        $query = $this->query($filters);
        $created = (clone $query)->count();
        $soldQuery = $this->sold(clone $query);
        $sold = (clone $soldQuery)->count();
        $soldIds = (clone $soldQuery)->pluck('quotations.id');
        $lost = (clone $query)->whereNotIn('quotations.id', $soldIds)
            ->where(function (Builder $query): void {
                $query->where('status', QuoteStatus::Declined->value)
                    ->orWhereHas('lostReason');
            })->count();
        $outstanding = (clone $query)
            ->whereNotIn('quotations.id', $soldIds)
            ->where('status', '!=', QuoteStatus::Declined->value)
            ->where('status', '!=', QuoteStatus::Expired->value)
            ->whereDoesntHave('lostReason')
            ->count();
        $recoverable = QuoteRecovery::query()
            ->whereIn('quotation_id', (clone $query)->select('quotations.id'))
            ->whereNotIn('status', [
                RecoveryStatus::Recovered->value,
                RecoveryStatus::NotRecoverable->value,
                RecoveryStatus::Closed->value,
            ])->count();

        $selections = InsurerQuoteSelection::query()
            ->whereIn('quotation_id', (clone $query)->select('quotations.id'))
            ->whereNull('superseded_at')
            ->get(['id', 'quotation_id', 'insurer_name', 'annual_premium', 'snapshot']);
        $soldSelections = $selections->whereIn('quotation_id', $soldIds->all());
        $written = $this->sumColumn($soldSelections, 'annual_premium');
        $customerPremiums = $this->snapshotAmounts($soldSelections, 'customer_total');
        $fees = $this->snapshotAmounts($soldSelections, 'adjustment.broker_charge');
        $discounts = $this->snapshotAmounts($selections, 'adjustment.commission_discount');
        $losses = $this->negativeAmounts($selections, 'adjustment.broker_charge');
        $commissionRows = PolicyTransaction::query()
            ->whereHas('policy', fn (Builder $query) => $query->whereIn('quotation_id', $soldIds))
            ->whereNotNull('commission')
            ->get(['commission', 'fees']);
        $commission = $commissionRows->isEmpty()
            ? null
            : $this->decimalSum($commissionRows->map(fn (PolicyTransaction $row): string => (string) $row->commission)->all());
        $estimatedParts = array_filter([$commission, $fees['amount']], fn (?string $amount): bool => $amount !== null);
        $estimated = $estimatedParts === [] ? null : $this->decimalSum(array_values($estimatedParts));
        $completed = $sold + $lost + $outstanding;
        $rate = $completed > 0 ? round(($sold / $completed) * 100, 1) : null;

        return [
            'filters' => $filters,
            'period' => $this->periodLabel($filters),
            'methodology' => 'Sold means a quotation stored as converted, a completed checkout, or a policy linked to the quotation. Drafts stay in quotations created. A missing premium, fee, or commission is left blank. Broker fees are the recorded selection adjustment. Commission is summed only from policy transactions. Estimated brokerage revenue adds those two recorded parts and is not written premium.',
            'sample_warning' => $completed < 5 ? 'Fewer than five quotations have a stored outcome in this filter, so the conversion rate is a small sample.' : null,
            'commercial' => $commercial,
            'created' => $created,
            'sold' => $sold,
            'conversion_rate' => $rate,
            'conversion_denominator' => $completed,
            'written_premium' => $written,
            'average_customer_premium' => $customerPremiums['count'] > 0 ? Money::of((float) $customerPremiums['amount'] / $customerPremiums['count']) : null,
            'customer_premium_count' => $customerPremiums['count'],
            'broker_fees' => $commercial ? $fees['amount'] : null,
            'broker_fee_count' => $commercial ? $fees['count'] : 0,
            'commission' => $commercial ? $commission : null,
            'commission_count' => $commercial ? $commissionRows->count() : 0,
            'estimated_revenue' => $commercial ? $estimated : null,
            'average_revenue_per_sale' => $commercial && $estimated !== null && $sold > 0
                ? Money::of((float) $estimated / $sold)
                : null,
            'discounts' => $commercial ? $discounts['amount'] : null,
            'discount_count' => $commercial ? $discounts['count'] : 0,
            'intentional_losses' => $commercial ? $losses['amount'] : null,
            'loss_count' => $commercial ? $losses['count'] : 0,
            'outstanding' => $outstanding,
            'lost' => $lost,
            'recoverable' => $recoverable,
            'by_agent' => $this->byAgent($query, $soldIds, $soldSelections, $commercial),
            'by_team' => $this->byTeam($query, $soldIds),
            'by_brand' => $this->byBrand($created, $sold),
            'by_product' => $this->grouped($query, 'product_id', $soldIds, fn (?string $id): string => Product::query()->find($id)?->name ?? 'Not recorded'),
            'by_insurer' => $this->bySelection($selections, 'insurer_name', $soldIds, $commercial),
            'by_scheme' => $this->byScheme($selections, $soldIds, $commercial),
            'trends' => $this->trends($query, $filters),
            'rows' => $this->rows(clone $query),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Quotation>
     */
    public function query(array $filters): Builder
    {
        $filters = $this->filters($filters);
        $from = filled($filters['from']) ? CarbonImmutable::parse((string) $filters['from'])->startOfDay() : null;
        $to = filled($filters['to']) ? CarbonImmutable::parse((string) $filters['to'])->endOfDay() : null;
        $teamUserIds = null;

        if (filled($filters['team'])) {
            $team = Team::query()->where('brand_id', Context::get('brand_id'))->find($filters['team']);
            $teamUserIds = $team?->users()->pluck('users.id')->all() ?? [];
        }

        return Quotation::query()
            ->when($from, fn (Builder $query) => $query->where('quotations.created_at', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('quotations.created_at', '<=', $to))
            ->when(filled($filters['product']), fn (Builder $query) => $query->where('product_id', $filters['product']))
            ->when(filled($filters['agent']), fn (Builder $query) => $query->where('created_by', $filters['agent']))
            ->when(filled($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($teamUserIds !== null, fn (Builder $query) => $query->whereIn('created_by', $teamUserIds))
            ->when(filled($filters['insurer']) || filled($filters['scheme']), function (Builder $query) use ($filters): void {
                $query->whereHas('selections', function (Builder $query) use ($filters): void {
                    $query->whereNull('superseded_at');

                    if (filled($filters['insurer'])) {
                        $query->where('insurer_name', $filters['insurer']);
                    }

                    if (filled($filters['scheme'])) {
                        $query->where('snapshot->scheme', $filters['scheme']);
                    }
                });
            });
    }

    /**
     * @param  Builder<Quotation>  $query
     * @return Builder<Quotation>
     */
    public function sold(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->where('status', QuoteStatus::Converted->value)
                ->orWhere('purchase_status', PurchaseStatus::CheckoutCompleted->value)
                ->orWhereHas('policy');
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{from: string, to: string, product: string, insurer: string, scheme: string, agent: string, team: string, status: string}
     */
    public function filters(array $filters): array
    {
        $status = (string) ($filters['status'] ?? '');

        return [
            'from' => $this->date((string) ($filters['from'] ?? '')),
            'to' => $this->date((string) ($filters['to'] ?? '')),
            'product' => (string) ($filters['product'] ?? ''),
            'insurer' => trim((string) ($filters['insurer'] ?? '')),
            'scheme' => trim((string) ($filters['scheme'] ?? '')),
            'agent' => (string) ($filters['agent'] ?? ''),
            'team' => (string) ($filters['team'] ?? ''),
            'status' => QuoteStatus::tryFrom($status)?->value ?? '',
        ];
    }

    /**
     * @param  array{from: string, to: string}  $filters
     */
    private function periodLabel(array $filters): string
    {
        if ($filters['from'] === '' && $filters['to'] === '') {
            return 'All stored quotations';
        }

        return ($filters['from'] !== '' ? CarbonImmutable::parse($filters['from'])->format('d/m/Y') : 'the first stored quotation')
            .' to '
            .($filters['to'] !== '' ? CarbonImmutable::parse($filters['to'])->format('d/m/Y') : 'today');
    }

    private function date(string $value): string
    {
        if ($value === '') {
            return '';
        }

        try {
            return CarbonImmutable::parse($value)->toDateString();
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param  Collection<int, InsurerQuoteSelection>  $rows
     * @return array{amount: ?string, count: int, missing: int}
     */
    private function sumColumn(Collection $rows, string $column): array
    {
        $amounts = $rows->map(fn (InsurerQuoteSelection $row): ?string => Money::of($row->getAttribute($column)))
            ->filter(fn (?string $amount): bool => $amount !== null)
            ->values();

        return [
            'amount' => $amounts->isEmpty() ? null : $this->decimalSum($amounts->all()),
            'count' => $amounts->count(),
            'missing' => $rows->count() - $amounts->count(),
        ];
    }

    /**
     * @param  Collection<int, InsurerQuoteSelection>  $rows
     * @return array{amount: ?string, count: int}
     */
    private function snapshotAmounts(Collection $rows, string $path): array
    {
        $amounts = $rows->map(fn (InsurerQuoteSelection $row): ?string => Money::of(data_get($row->snapshot, $path)))
            ->filter(fn (?string $amount): bool => $amount !== null)
            ->values();

        return [
            'amount' => $amounts->isEmpty() ? null : $this->decimalSum($amounts->all()),
            'count' => $amounts->count(),
        ];
    }

    /**
     * @param  Collection<int, InsurerQuoteSelection>  $rows
     * @return array{amount: ?string, count: int}
     */
    private function negativeAmounts(Collection $rows, string $path): array
    {
        $amounts = $rows->map(fn (InsurerQuoteSelection $row): ?string => Money::of(data_get($row->snapshot, $path)))
            ->filter(fn (?string $amount): bool => $amount !== null && (float) $amount < 0)
            ->map(fn (string $amount): string => Money::of(abs((float) $amount)) ?? '0.00')
            ->values();

        return [
            'amount' => $amounts->isEmpty() ? null : $this->decimalSum($amounts->all()),
            'count' => $amounts->count(),
        ];
    }

    /**
     * @param  list<string>  $amounts
     */
    private function decimalSum(array $amounts): string
    {
        return Money::sum(...$amounts);
    }

    /**
     * @param  Builder<Quotation>  $query
     * @param  Collection<int, mixed>  $soldIds
     * @param  Collection<int, InsurerQuoteSelection>  $soldSelections
     * @return list<array{name: string, created: int, sold: int, written_premium: ?string}>
     */
    private function byAgent(Builder $query, Collection $soldIds, Collection $soldSelections, bool $commercial): array
    {
        $rows = (clone $query)->selectRaw('created_by, count(*) as created')->groupBy('created_by')->get();
        $names = User::query()->whereIn('id', $rows->pluck('created_by')->filter())->pluck('name', 'id');
        $owners = (clone $query)->pluck('created_by', 'quotations.id');

        return $rows->map(function ($row) use ($names, $soldIds, $soldSelections, $owners, $commercial): array {
            $sold = $owners->filter(fn (mixed $owner, mixed $id): bool => (string) $owner === (string) $row->created_by && $soldIds->contains($id))->count();
            $premium = $commercial
                ? $this->sumColumn($soldSelections->filter(fn (InsurerQuoteSelection $selection): bool => (string) ($owners[$selection->quotation_id] ?? '') === (string) $row->created_by), 'annual_premium')['amount']
                : null;

            return [
                'name' => $names[$row->created_by] ?? 'Not recorded',
                'created' => (int) $row->created,
                'sold' => $sold,
                'written_premium' => $premium,
            ];
        })->sortByDesc('sold')->values()->all();
    }

    /**
     * @param  Builder<Quotation>  $query
     * @param  Collection<int, mixed>  $soldIds
     * @return list<array{name: string, created: int, sold: int}>
     */
    private function byTeam(Builder $query, Collection $soldIds): array
    {
        $brandId = Context::get('brand_id');

        return Team::query()
            ->when(is_string($brandId) && $brandId !== '', fn (Builder $team) => $team->where('brand_id', $brandId))
            ->with('users:id')
            ->get()
            ->map(function (Team $team) use ($query, $soldIds): array {
                $ids = $team->users->pluck('id')->all();

                return [
                    'name' => $team->name,
                    'created' => (clone $query)->whereIn('created_by', $ids)->count(),
                    'sold' => (clone $query)->whereIn('created_by', $ids)->whereIn('quotations.id', $soldIds)->count(),
                ];
            })
            ->filter(fn (array $row): bool => $row['created'] > 0)
            ->values()
            ->all();
    }

    /**
     * @return list<array{name: string, created: int, sold: int}>
     */
    private function byBrand(int $created, int $sold): array
    {
        return [[
            'name' => (string) (Context::get('brand_name') ?: 'Selected brokerage'),
            'created' => $created,
            'sold' => $sold,
        ]];
    }

    /**
     * @param  Builder<Quotation>  $query
     * @param  Collection<int, mixed>  $soldIds
     * @param  callable(?string): string  $label
     * @return list<array{name: string, created: int, sold: int}>
     */
    private function grouped(Builder $query, string $column, Collection $soldIds, callable $label): array
    {
        return (clone $query)->selectRaw($column.' as bucket, count(*) as created')
            ->groupBy($column)
            ->get()
            ->map(fn ($row): array => [
                'name' => $label($row->bucket),
                'created' => (int) $row->created,
                'sold' => (clone $query)->where($column, $row->bucket)->whereIn('quotations.id', $soldIds)->count(),
            ])
            ->sortByDesc('created')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, InsurerQuoteSelection>  $selections
     * @param  Collection<int, mixed>  $soldIds
     * @return list<array{name: string, created: int, sold: int, written_premium: ?string}>
     */
    private function bySelection(Collection $selections, string $column, Collection $soldIds, bool $commercial): array
    {
        return $selections->groupBy(fn (InsurerQuoteSelection $selection): string => (string) ($selection->getAttribute($column) ?: 'Not recorded'))
            ->map(fn (Collection $rows, string $name): array => $this->selectionSplit($rows, $name, $soldIds, $commercial))
            ->sortByDesc('created')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, InsurerQuoteSelection>  $selections
     * @param  Collection<int, mixed>  $soldIds
     * @return list<array{name: string, created: int, sold: int, written_premium: ?string}>
     */
    private function byScheme(Collection $selections, Collection $soldIds, bool $commercial): array
    {
        return $selections->groupBy(fn (InsurerQuoteSelection $selection): string => (string) (data_get($selection->snapshot, 'scheme') ?: 'Not recorded'))
            ->map(fn (Collection $rows, string $name): array => $this->selectionSplit($rows, $name, $soldIds, $commercial))
            ->sortByDesc('created')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, InsurerQuoteSelection>  $rows
     * @param  Collection<int, mixed>  $soldIds
     * @return array{name: string, created: int, sold: int, written_premium: ?string}
     */
    private function selectionSplit(Collection $rows, string $name, Collection $soldIds, bool $commercial): array
    {
        $soldRows = $rows->filter(fn (InsurerQuoteSelection $selection): bool => $soldIds->contains($selection->quotation_id))->values();

        return [
            'name' => $name,
            'created' => $rows->count(),
            'sold' => $soldRows->count(),
            'written_premium' => $commercial ? $this->sumColumn($soldRows, 'annual_premium')['amount'] : null,
        ];
    }

    /**
     * @param  Builder<Quotation>  $query
     * @param  array{from: string, to: string}  $filters
     * @return list<array{month: string, created: int, sold: int, conversion_rate: ?float}>
     */
    private function trends(Builder $query, array $filters): array
    {
        $end = filled($filters['to']) ? CarbonImmutable::parse($filters['to']) : CarbonImmutable::now();
        $start = filled($filters['from']) ? CarbonImmutable::parse($filters['from']) : $end->subMonths(5)->startOfMonth();
        $rows = [];
        $cursor = $start->startOfMonth();

        while ($cursor->lessThanOrEqualTo($end->startOfMonth()) && count($rows) < 18) {
            $monthEnd = $cursor->endOfMonth();
            $created = (clone $query)->whereBetween('quotations.created_at', [$cursor, $monthEnd])->count();
            $sold = $this->sold((clone $query)->whereBetween('quotations.created_at', [$cursor, $monthEnd]))->count();
            $rows[] = [
                'month' => $cursor->format('M Y'),
                'created' => $created,
                'sold' => $sold,
                'conversion_rate' => $created > 0 ? round(($sold / $created) * 100, 1) : null,
            ];
            $cursor = $cursor->addMonth();
        }

        return $rows;
    }

    /**
     * @param  Builder<Quotation>  $query
     * @return list<array{id: string, reference: string, status: string, created: string}>
     */
    private function rows(Builder $query): array
    {
        return $query->latest('quotations.created_at')->limit(500)->get(['id', 'reference', 'status', 'created_at'])
            ->map(fn (Quotation $quotation): array => [
                'id' => $quotation->id,
                'reference' => $quotation->reference,
                'status' => $quotation->status->label(),
                'created' => $quotation->created_at?->timezone(config('eolas.display_timezone'))->format('d/m/Y') ?? '',
            ])->all();
    }
}
