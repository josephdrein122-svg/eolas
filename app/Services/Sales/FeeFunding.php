<?php

namespace App\Services\Sales;

use App\Models\BrokerLossPolicy;
use App\Models\BrokerSchemeControl;
use App\Models\DiscountApproval;
use App\Models\InsurerQuoteOption;
use App\Models\ProviderScheme;
use App\Models\Scopes\BrandScope;
use App\Models\User;
use App\Services\Pricing\SchemeCatalogue;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Splits an additional customer reduction into known broker fee, permitted commission, and brokerage shortfall.
 * It does not invent commission or treat the insurer premium as the remittance.
 */
class FeeFunding
{
    public function __construct(private SchemeCatalogue $schemes) {}

    /**
     * @param  array<string, mixed>  $price
     * @return array<string, mixed>
     */
    public function assess(InsurerQuoteOption $option, array $price, string $reduction): array
    {
        $response = is_array($option->response_data) ? $option->response_data : [];
        $remittance = $this->amount($response, ['insurer_remittance', 'remittance', 'amount_payable_to_insurer']);
        $commission = $this->amount($response, ['commission_receivable', 'broker_commission', 'insurer_commission']);
        $published = (string) ($price['standard_broker_fees'] ?? '0.00');
        $optionFeeKnown = $option->broker_fee !== null && $option->broker_fee !== '';
        $brokerKnown = $optionFeeKnown || Money::greaterThan($published, '0.00');
        $brokerPool = $brokerKnown
            ? Money::sum($published, $optionFeeKnown ? (Money::of($option->broker_fee) ?? '0.00') : '0.00')
            : '0.00';
        $fromBroker = $brokerKnown
            ? (Money::greaterThan($reduction, $brokerPool) ? $brokerPool : $reduction)
            : '0.00';
        $remainder = Money::minus($reduction, $fromBroker);
        $room = $this->commissionRoom($option, $price);
        $fromCommission = Money::greaterThan($remainder, $room) ? $room : $remainder;
        $uncovered = Money::minus($remainder, $fromCommission);
        $loss = Money::greaterThan($uncovered, '0.00');
        $schemeTotal = (string) ($price['scheme_total'] ?? $price['standard_total'] ?? $price['customer_total']);
        $before = (string) ($price['standard_total'] ?? $price['customer_total']);
        $existingAgent = Money::greaterThan($schemeTotal, $before) ? Money::minus($schemeTotal, $before) : '0.00';
        $option->loadMissing('quoteVersion.quotation.product');
        $net = null;

        if ($remittance !== null && $commission !== null && $brokerKnown && $option->ipt !== null && $option->fees !== null) {
            $net = Money::minus(
                Money::sum($commission, $brokerPool),
                Money::sum((string) ($price['standard_commission'] ?? '0.00'), $reduction),
            );
        }

        return [
            'path' => $loss ? 'loss' : 'funded',
            'source' => $loss ? 'broker_loss' : (Money::greaterThan($fromBroker, '0.00') ? 'broker_fee' : 'commission'),
            'broker' => $fromBroker,
            'commission' => $fromCommission,
            'uncovered' => $uncovered,
            'available' => Money::sum($brokerPool, $room),
            'broker_known' => $brokerKnown,
            'broker_pool' => $brokerKnown ? $brokerPool : null,
            'commission_room' => $room,
            'margin_unknown' => $remittance === null,
            'remittance' => $remittance,
            'commission_receivable' => $commission,
            'ipt' => $option->ipt !== null && $option->ipt !== '' ? (Money::of($option->ipt) ?? '0.00') : null,
            'insurer_fees' => $option->fees !== null && $option->fees !== '' ? (Money::of($option->fees) ?? '0.00') : null,
            'insurer_premium' => (string) ($price['original_total'] ?? $option->total),
            'scheme_label' => $price['scheme_adjustment_label'] ?? null,
            'scheme_total' => $schemeTotal,
            'rules' => array_values(array_filter(is_array($price['rule_badges'] ?? null) ? $price['rule_badges'] : [])),
            'existing_agent_discount' => $existingAgent,
            'customer_before' => $before,
            'proposed' => Money::minus($before, $reduction),
            'requested_reduction' => $reduction,
            'net_contribution' => $net,
            'loss_basis' => $loss ? 'uncovered_customer_reduction' : null,
            'product_code' => (string) ($option->quoteVersion?->quotation?->product?->code ?? ''),
            'scheme_code' => trim((string) ($response['scheme_id'] ?? $response['scheme'] ?? '')),
        ];
    }

    /**
     * @param  array<string, mixed>  $position
     * @param  array{confirm_loss?: bool, confirm_remittance?: bool, acknowledge_review?: bool}  $confirmation
     */
    public function authoriseLoss(User $user, string $brandId, array $position, ?string $reason, array $confirmation, SalesAuthorityResolver $authority): void
    {
        $policy = BrokerLossPolicy::settings($brandId);
        $loss = (string) ($position['uncovered'] ?? '0.00');

        if (! $policy->permitted) {
            throw ValidationException::withMessages([
                'decision' => 'Loss-making sales are not permitted for this brand.',
            ]);
        }

        if ($this->prohibited($policy, $position)) {
            throw ValidationException::withMessages([
                'decision' => 'This product or insurer scheme does not permit a loss-making adjustment.',
            ]);
        }

        if ($policy->reason_required && strlen(trim((string) $reason)) < 10) {
            throw ValidationException::withMessages([
                'notes' => 'Enter the commercial reason for absorbing this loss.',
            ]);
        }

        if (($confirmation['confirm_loss'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'confirm_loss' => 'Confirm the brokerage-funded shortfall of '.Money::format($loss).'.',
            ]);
        }

        if (($confirmation['confirm_remittance'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'confirm_remittance' => 'Confirm the brokerage will still meet the insurer remittance and tax.',
            ]);
        }

        if (($position['margin_unknown'] ?? false) === true && ($confirmation['acknowledge_review'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'acknowledge_review' => 'Margin unknown — Financial review required. The insurer remittance was not returned.',
            ]);
        }

        if ($policy->finance_approval_required && ! $authority->isFinance($user, $brandId) && ! $authority->isDirector($user, $brandId)) {
            throw ValidationException::withMessages([
                'decision' => 'This loss also needs finance or director approval.',
            ]);
        }

        $director = $authority->isDirector($user, $brandId);
        $ceiling = $director ? (string) ($policy->director_limit ?? '0.00') : (string) ($policy->manager_limit ?? '0.00');

        if (! $director && $policy->director_required_above !== null && Money::greaterThan($loss, (string) $policy->director_required_above)) {
            throw ValidationException::withMessages([
                'decision' => 'This loss needs a director. It is above the manager threshold.',
            ]);
        }

        if (! $director && ! $authority->canApprove($user, $brandId)) {
            throw ValidationException::withMessages([
                'decision' => 'You are not authorised to approve a brokerage loss.',
            ]);
        }

        if (Money::greaterThan($loss, $ceiling)) {
            throw ValidationException::withMessages([
                'decision' => $director
                    ? 'This loss is above the director limit for this brand.'
                    : 'This loss is above your authority. A director has to approve it.',
            ]);
        }

        if ($policy->monthly_budget !== null && Money::greaterThan(Money::sum($this->usedThisMonth($brandId), $loss), (string) $policy->monthly_budget)) {
            throw ValidationException::withMessages([
                'decision' => 'This loss would exceed the monthly loss budget.',
            ]);
        }
    }

    /**
     * @return array{count: int, total: string, budget: ?string, used: string, by_manager: array<string, string>, by_product: array<string, string>, by_scheme: array<string, string>, reasons: list<string>}
     */
    public function report(string $brandId): array
    {
        $policy = BrokerLossPolicy::settings($brandId);
        $rows = $this->monthLosses($brandId);
        $byManager = [];
        $byProduct = [];
        $byScheme = [];
        $reasons = [];
        $total = '0.00';

        foreach ($rows as $approval) {
            $loss = $this->recordedLoss($approval);
            $total = Money::sum($total, $loss);
            $manager = $approval->decider?->name ?? 'Unknown manager';
            $byManager[$manager] = Money::sum($byManager[$manager] ?? '0.00', $loss);
            $product = (string) ($approval->funding_breakdown['product_code'] ?? $approval->quotation?->product?->code ?? 'Unknown');
            $byProduct[$product] = Money::sum($byProduct[$product] ?? '0.00', $loss);
            $scheme = (string) ($approval->funding_breakdown['scheme_code'] ?? 'Unknown');
            $byScheme[$scheme] = Money::sum($byScheme[$scheme] ?? '0.00', $loss);
            $reason = trim((string) $approval->decision_notes);

            if ($reason !== '') {
                $reasons[] = $reason;
            }
        }

        return [
            'count' => $rows->count(),
            'total' => $total,
            'budget' => $policy->monthly_budget !== null ? (string) $policy->monthly_budget : null,
            'used' => $total,
            'by_manager' => $byManager,
            'by_product' => $byProduct,
            'by_scheme' => $byScheme,
            'reasons' => array_values(array_unique($reasons)),
        ];
    }

    public function usedThisMonth(string $brandId): string
    {
        return $this->monthLosses($brandId)->reduce(
            fn (string $carry, DiscountApproval $approval): string => Money::sum($carry, $this->recordedLoss($approval)),
            '0.00',
        );
    }

    /**
     * @param  array<string, mixed>  $price
     */
    private function commissionRoom(InsurerQuoteOption $option, array $price): string
    {
        $option->loadMissing('quoteVersion.quotation');
        $quotation = $option->quoteVersion?->quotation;
        $key = $quotation === null ? null : $this->schemes->keyForQuote($option);

        if ($quotation === null || $key === null) {
            return '0.00';
        }

        $scheme = ProviderScheme::query()
            ->withoutGlobalScope(BrandScope::class)
            ->with('control')
            ->where('brand_id', $quotation->brand_id)
            ->where('provider_key', $key)
            ->first();
        $control = $scheme?->control;
        $applied = (string) ($price['standard_commission'] ?? $price['commission_discount'] ?? '0.00');

        if (! $control instanceof BrokerSchemeControl || $control->funding_source !== 'commission' || $control->permitted_limit === null || $control->approved_at === null || $control->adjustment_status !== 'active') {
            return '0.00';
        }

        return Money::greaterThan((string) $control->permitted_limit, $applied)
            ? Money::minus((string) $control->permitted_limit, $applied)
            : '0.00';
    }

    /**
     * @param  array<string, mixed>  $response
     * @param  list<string>  $keys
     */
    private function amount(array $response, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($response[$key]) && is_numeric($response[$key])) {
                return Money::of($response[$key]);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $position
     */
    private function prohibited(BrokerLossPolicy $policy, array $position): bool
    {
        $products = array_map(fn (mixed $code): string => strtolower(trim((string) $code)), $policy->prohibited_products ?? []);
        $schemes = array_map(fn (mixed $code): string => strtolower(trim((string) $code)), $policy->prohibited_schemes ?? []);

        return ($position['product_code'] !== '' && in_array(strtolower((string) $position['product_code']), $products, true))
            || ($position['scheme_code'] !== '' && in_array(strtolower((string) $position['scheme_code']), $schemes, true));
    }

    /**
     * @return Collection<int, DiscountApproval>
     */
    private function monthLosses(string $brandId): Collection
    {
        return DiscountApproval::query()
            ->with(['decider', 'quotation.product'])
            ->where('brand_id', $brandId)
            ->where('adjustment', 'fee')
            ->where('funding_source', 'broker_loss')
            ->where('status', 'approved')
            ->where('decided_at', '>=', now()->startOfMonth())
            ->get();
    }

    private function recordedLoss(DiscountApproval $approval): string
    {
        $stored = is_array($approval->funding_breakdown) ? $approval->funding_breakdown : [];

        return Money::of($stored['authorised_shortfall'] ?? $stored['uncovered'] ?? null) ?? '0.00';
    }
}
