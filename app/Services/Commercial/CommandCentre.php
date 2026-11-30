<?php

namespace App\Services\Commercial;

use App\Enums\AgreementStatus;
use App\Enums\QuoteStatus;
use App\Models\InsurancePolicy;
use App\Models\InsurerAgreement;
use App\Models\InsurerInstruction;
use App\Models\PolicyTransaction;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Renewal;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;

class CommandCentre
{
    /**
     * @return array<string, mixed>
     */
    public function present(string $period, ?string $productId, bool $includeFinance): array
    {
        [$start, $end, $previousStart, $previousEnd] = $this->windows($period);
        $quotes = $this->quotes($start, $end, $productId);
        $previousQuotes = $this->quotes($previousStart, $previousEnd, $productId);

        return [
            'period' => $period,
            'product_id' => $productId,
            'window' => ['from' => $start, 'to' => $end],
            'previous_window' => ['from' => $previousStart, 'to' => $previousEnd],
            'quotes' => $quotes,
            'previous_quotes' => $previousQuotes,
            'policies' => $this->policies($start, $end, $productId),
            'previous_policies' => $this->policies($previousStart, $previousEnd, $productId),
            'finance' => $includeFinance ? $this->finance($start, $end, $productId) : null,
            'by_product' => $this->byProduct($start, $end),
            'renewals' => Renewal::query()
                ->with('policy.customer')
                ->whereDate('renewal_date', '>=', now()->toDateString())
                ->whereDate('renewal_date', '<=', now()->addDays((int) config('eolas.renewal_horizon_days', 60))->toDateString())
                ->orderBy('renewal_date')
                ->limit(8)
                ->get(),
            'approvals' => InsurerAgreement::query()
                ->with(['product', 'insurer'])
                ->where('status', AgreementStatus::PendingApproval)
                ->latest()
                ->limit(8)
                ->get(),
            'expiring' => InsurerAgreement::query()
                ->with(['product', 'insurer', 'scheme'])
                ->where('status', AgreementStatus::Published)
                ->whereNotNull('effective_until')
                ->whereDate('effective_until', '>=', now()->toDateString())
                ->whereDate('effective_until', '<=', now()->addDays(30)->toDateString())
                ->orderBy('effective_until')
                ->limit(8)
                ->get(),
            'notices' => InsurerInstruction::query()
                ->with(['product', 'insurer'])
                ->visible()
                ->where('pinned', true)
                ->latest()
                ->limit(8)
                ->get(),
            'products' => Product::query()
                ->where('status', 'active')
                ->whereHas('brands', fn ($query) => $query->where('brands.id', Context::get('brand_id'))->where('brand_product.is_active', true))
                ->brokerCatalogue()
                ->get(),
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: Carbon, 3: Carbon}
     */
    private function windows(string $period): array
    {
        $end = now();
        $start = match ($period) {
            'today' => now()->startOfDay(),
            'week' => now()->startOfWeek(),
            'year' => now()->startOfYear(),
            default => now()->startOfMonth(),
        };
        $seconds = max(1, $start->diffInSeconds($end));
        $previousEnd = $start->copy();
        $previousStart = $start->copy()->subSeconds($seconds);

        return [$start, $end, $previousStart, $previousEnd];
    }

    /**
     * @return array{total: int, quoted: int, referred: int, declined: int, converted: int}
     */
    private function quotes(CarbonInterface $start, CarbonInterface $end, ?string $productId): array
    {
        $query = Quotation::query()->whereBetween('created_at', [$start, $end]);

        if ($productId) {
            $query->where('product_id', $productId);
        }

        $rows = $query->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');

        return [
            'total' => (int) $rows->sum(),
            'quoted' => (int) ($rows[QuoteStatus::Quoted->value] ?? 0),
            'referred' => (int) ($rows[QuoteStatus::Referred->value] ?? 0),
            'declined' => (int) ($rows[QuoteStatus::Declined->value] ?? 0),
            'converted' => (int) ($rows[QuoteStatus::Converted->value] ?? 0),
        ];
    }

    private function policies(CarbonInterface $start, CarbonInterface $end, ?string $productId): int
    {
        $query = InsurancePolicy::query()->whereBetween('inception_date', [$start->toDateString(), $end->toDateString()]);

        if ($productId) {
            $query->where('product_id', $productId);
        }

        return $query->count();
    }

    /**
     * @return array{gross_premium: string, commission: string, coverage: string}
     */
    private function finance(CarbonInterface $start, CarbonInterface $end, ?string $productId): array
    {
        $query = InsurancePolicy::query()->whereBetween('inception_date', [$start->toDateString(), $end->toDateString()]);

        if ($productId) {
            $query->where('product_id', $productId);
        }

        $policyIds = $query->pluck('id');

        return [
            'gross_premium' => (string) PolicyTransaction::query()->whereIn('policy_id', $policyIds)->sum('gross_premium'),
            'commission' => (string) PolicyTransaction::query()->whereIn('policy_id', $policyIds)->sum('commission'),
            'coverage' => $policyIds->isEmpty()
                ? 'No policies incepted in this period, so there is no stored transaction total.'
                : 'Totals are the stored policy transactions for policies incepted in this period. They are not a reconciled bordereau.',
        ];
    }

    /**
     * @return list<array{name: string, quotes: int, policies: int}>
     */
    private function byProduct(CarbonInterface $start, CarbonInterface $end): array
    {
        $quotes = Quotation::query()
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('product_id, count(*) as aggregate')
            ->groupBy('product_id')
            ->pluck('aggregate', 'product_id');
        $policies = InsurancePolicy::query()
            ->whereBetween('inception_date', [$start->toDateString(), $end->toDateString()])
            ->selectRaw('product_id, count(*) as aggregate')
            ->groupBy('product_id')
            ->pluck('aggregate', 'product_id');
        $names = Product::query()->whereIn('id', $quotes->keys()->merge($policies->keys())->unique())->pluck('name', 'id');

        return $names->map(fn (string $name, string $id): array => [
            'name' => $name,
            'quotes' => (int) ($quotes[$id] ?? 0),
            'policies' => (int) ($policies[$id] ?? 0),
        ])->values()->all();
    }
}
