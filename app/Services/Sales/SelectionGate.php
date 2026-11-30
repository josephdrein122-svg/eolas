<?php

namespace App\Services\Sales;

use App\Enums\InsurerOutcome;
use App\Models\BrokerReferral;
use App\Models\DiscountApproval;
use App\Models\InsurerQuoteOption;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

class SelectionGate
{
    /** @var array<string, Collection<int, DiscountApproval>> */
    private array $approvals = [];

    /** @var array<string, Collection<int, BrokerReferral>> */
    private array $referrals = [];

    public function remember(Collection $optionIds): void
    {
        $ids = $optionIds
            ->filter(fn (mixed $id): bool => is_string($id) && $id !== '' && ! isset($this->approvals[$id]))
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        $approvals = DiscountApproval::query()
            ->whereIn('insurer_quote_option_id', $ids)
            ->latest()
            ->get()
            ->groupBy('insurer_quote_option_id');
        $referrals = BrokerReferral::query()
            ->whereIn('insurer_quote_option_id', $ids)
            ->get()
            ->groupBy('insurer_quote_option_id');

        foreach ($ids as $id) {
            $this->approvals[$id] = $approvals->get($id, collect());
            $this->referrals[$id] = $referrals->get($id, collect());
        }
    }
    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public function decorate(InsurerQuoteOption $option, array $result): array
    {
        $result['scheme_total'] = (string) $result['customer_total'];
        $result['scheme_adjustment_label'] = $result['adjustment_label'] ?? null;
        $result['standard_broker_fees'] = (string) ($result['broker_fees'] ?? '0.00');
        $result['standard_commission'] = (string) ($result['commission_discount'] ?? '0.00');
        $fee = Money::of($option->agent_fee_adjustment);

        if ($fee !== null && BigDecimal::of($fee)->isNegative()) {
            $result = $this->applyApprovedLegacy($option, $result);
            $result['standard_total'] = (string) $result['customer_total'];
            $result['standard_commission'] = (string) ($result['commission_discount'] ?? '0.00');
            $result = $this->decorateFee($option, $result, $fee);
        } elseif ($fee !== null && BigDecimal::of($fee)->isPositive() && ($result['excluded'] ?? false) !== true) {
            $result = $this->applyApprovedLegacy($option, $result);
            $result['standard_total'] = (string) $result['customer_total'];
            $result['standard_commission'] = (string) ($result['commission_discount'] ?? '0.00');
            $result = $this->applyAmount($result, $fee, 'fee included', true);
        } elseif ($option->agent_fee_adjustment === null) {
            $result = $this->decorateLegacy($option, $result);
            $result['standard_total'] = (string) $result['customer_total'];
            $result['standard_commission'] = (string) ($result['commission_discount'] ?? $result['standard_commission']);
        } else {
            $result['standard_total'] = (string) $result['customer_total'];
        }

        $result['selection_blocked'] = $this->blocked($option, $result);

        if ($result['selection_blocked'] === true) {
            $result['customer_review'] = true;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $price
     */
    public function blocked(InsurerQuoteOption $option, array $price): bool
    {
        if (($price['excluded'] ?? false) === true || $option->outcome === InsurerOutcome::Declined) {
            return true;
        }

        $open = $this->referralsFor($option->id)->contains(
            fn (BrokerReferral $referral): bool => in_array($referral->status, ['open', 'more_information', 'referred_to_insurer', 'awaiting_insurer'], true)
                && $referral->kind !== 'scheme_exclusion',
        );

        if ($open) {
            return true;
        }

        if (($price['referral'] ?? false) !== true) {
            return false;
        }

        $ruleIds = is_array($price['referral_rule_ids'] ?? null) ? $price['referral_rule_ids'] : [];

        if ($ruleIds === []) {
            return true;
        }

        foreach ($ruleIds as $ruleId) {
            $approved = $this->referralsFor($option->id)->contains(
                fn (BrokerReferral $referral): bool => $referral->pricing_rule_id === $ruleId && $referral->status === 'approved',
            );

            if (! $approved) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function apply(DiscountApproval $approval, InsurerQuoteOption $option, array $result): array
    {
        $base = (string) $result['customer_total'];
        $insurerTotal = Money::of($option->total) ?? (string) $option->total;
        $current = ($result['excluded'] ?? false) === true
            || (string) $approval->insurer_total !== $insurerTotal
            || (string) $approval->existing_price !== $base
            || ($approval->expires_at !== null && $approval->expires_at->isPast());

        if ($current) {
            $result['adjustment_issue'] = trim(((string) ($result['adjustment_issue'] ?? '')).' This approval is against an earlier price.');

            return $result;
        }

        if ($approval->funding_source === 'commission' && BigDecimal::of((string) ($result['commission_discount'] ?? '0'))->isGreaterThan('0')) {
            $result['adjustment_issue'] = trim(((string) ($result['adjustment_issue'] ?? '')).' A discount is already included.');

            return $result;
        }

        $amount = (string) $approval->adjustment_amount;
        $next = $approval->adjustment === 'increase' ? Money::sum($base, $amount) : Money::minus($base, $amount);

        if ($approval->adjustment !== 'increase' && Money::greaterThan($amount, $base)) {
            return $result;
        }

        $result['applied'] = true;
        $result['adjustment_applied'] = true;
        $result['customer_total'] = $next;
        $result['adjustment_amount'] = Money::sum((string) ($result['adjustment_amount'] ?? '0.00'), $amount);
        $label = $this->label($amount, $approval->adjustment === 'increase' ? 'broker charge' : 'discount');
        $result['adjustment_label'] = implode(' · ', array_values(array_filter(
            [$result['adjustment_label'] ?? null, $label],
            fn (mixed $part): bool => filled($part),
        )));

        if ($approval->adjustment === 'increase') {
            $result['broker_charge'] = Money::sum((string) ($result['broker_charge'] ?? '0.00'), $amount);
            $result['broker_fees'] = Money::sum((string) ($result['broker_fees'] ?? '0.00'), $amount);
        } elseif ($approval->funding_source === 'commission') {
            $result['commission_discount'] = Money::sum((string) ($result['commission_discount'] ?? '0.00'), $amount);
            $result['discount'] = Money::sum((string) ($result['discount'] ?? '0.00'), $amount);
        }

        $result['lines'][] = $label.'. The insurer premium is unchanged.';
        $result['approved_adjustment'] = true;

        return $result;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function applyApprovedLegacy(InsurerQuoteOption $option, array $result): array
    {
        $approved = $this->latestApproval(
            $option->id,
            fn (DiscountApproval $approval): bool => $approval->adjustment !== 'fee' && $approval->status === 'approved',
        );

        if ($approved instanceof DiscountApproval && ($result['excluded'] ?? false) !== true) {
            return $this->apply($approved, $option, $result);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function decorateLegacy(InsurerQuoteOption $option, array $result): array
    {
        $pending = $this->latestApproval(
            $option->id,
            fn (DiscountApproval $approval): bool => $approval->adjustment !== 'fee' && $approval->status === 'pending',
        );

        if ($pending instanceof DiscountApproval) {
            $result['pending_approval'] = true;
            $result['approval_message'] = 'Manager approval required.';
            $result['proposed_price'] = (string) $pending->proposed_price;
        }

        $approved = $this->latestApproval(
            $option->id,
            fn (DiscountApproval $approval): bool => $approval->adjustment !== 'fee' && $approval->status === 'approved',
        );

        if ($approved instanceof DiscountApproval && ! $pending instanceof DiscountApproval && ($result['excluded'] ?? false) !== true) {
            $result = $this->apply($approved, $option, $result);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function decorateFee(InsurerQuoteOption $option, array $result, string $fee): array
    {
        $reduction = (string) BigDecimal::of($fee)->abs()->toScale(2);
        $result['fee_adjustment'] = $fee;
        $open = $this->latestApproval(
            $option->id,
            fn (DiscountApproval $approval): bool => $approval->adjustment === 'fee' && in_array($approval->status, ['pending', 'amend', 'escalated'], true),
        );

        if ($open instanceof DiscountApproval) {
            $breakdown = is_array($open->funding_breakdown) ? $open->funding_breakdown : [];
            $loss = ($breakdown['path'] ?? '') === 'loss';
            $result['pending_approval'] = true;
            $result['fee_status'] = (string) $open->status;
            $result['approval_message'] = match ($open->status) {
                'amend' => 'A manager asked for this reduction to be amended.',
                'escalated' => 'Escalated to a director. The proposed price is not an approved offer.',
                default => $loss
                    ? 'Saved — Loss-making adjustment requires approval'
                    : 'Saved — Awaiting manager approval',
            };
            $result['proposed_price'] = (string) $open->proposed_price;
            $result['fee_label'] = $this->spoken($reduction).' additional reduction — '.match ($open->status) {
                'amend' => 'Amendment requested',
                'escalated' => 'With a director',
                default => $loss ? 'Loss-making adjustment requires approval' : 'Awaiting manager approval',
            };

            return $result;
        }

        $approved = $this->latestApproval(
            $option->id,
            fn (DiscountApproval $approval): bool => $approval->adjustment === 'fee' && $approval->status === 'approved',
        );
        $insurerTotal = Money::of($option->total) ?? (string) $option->total;
        $matches = $approved instanceof DiscountApproval
            && (string) $approved->adjustment_amount === $reduction
            && (string) $approved->insurer_total === $insurerTotal
            && (string) $approved->existing_price === (string) $result['standard_total']
            && ($result['excluded'] ?? false) !== true;

        if ($matches) {
            $result = $this->applyAmount($result, $reduction, 'additional reduction included', false);
            $result['fee_status'] = 'approved';
            $result['approved_adjustment'] = true;

            return $result;
        }

        $rejected = $this->latestApproval(
            $option->id,
            fn (DiscountApproval $approval): bool => $approval->adjustment === 'fee' && $approval->status === 'rejected',
        );

        if ($rejected instanceof DiscountApproval) {
            $result['fee_status'] = 'rejected';
            $result['proposed_price'] = (string) $rejected->proposed_price;
            $result['approval_message'] = 'This reduction was rejected. Payment stays blocked until the fee is changed.';
            $result['fee_label'] = $this->spoken($reduction).' additional reduction — Rejected';
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function applyAmount(array $result, string $amount, string $word, bool $increase): array
    {
        $base = (string) $result['customer_total'];
        $next = $increase ? Money::sum($base, $amount) : Money::minus($base, $amount);

        if (! $increase && Money::greaterThan($amount, $base)) {
            return $result;
        }

        $result['applied'] = true;
        $result['adjustment_applied'] = true;
        $result['customer_total'] = $next;
        $result['adjustment_amount'] = Money::sum((string) ($result['adjustment_amount'] ?? '0.00'), $amount);
        $label = $this->spoken($amount).' '.$word;
        $result['adjustment_label'] = implode(' · ', array_values(array_filter(
            [$result['adjustment_label'] ?? null, $label],
            fn (mixed $part): bool => filled($part),
        )));
        $result['fee_label'] = $label;

        if ($increase) {
            $result['broker_charge'] = Money::sum((string) ($result['broker_charge'] ?? '0.00'), $amount);
            $result['broker_fees'] = Money::sum((string) ($result['broker_fees'] ?? '0.00'), $amount);
        }

        $result['lines'][] = $label.'. The insurer premium is unchanged.';

        return $result;
    }

    private function latestApproval(string $optionId, callable $filter): ?DiscountApproval
    {
        $approval = $this->approvalsFor($optionId)->first($filter);

        return $approval instanceof DiscountApproval ? $approval : null;
    }

    /**
     * @return Collection<int, DiscountApproval>
     */
    private function approvalsFor(string $optionId): Collection
    {
        if (isset($this->approvals[$optionId])) {
            return $this->approvals[$optionId];
        }

        return DiscountApproval::query()
            ->where('insurer_quote_option_id', $optionId)
            ->latest()
            ->get();
    }

    /**
     * @return Collection<int, BrokerReferral>
     */
    private function referralsFor(string $optionId): Collection
    {
        if (isset($this->referrals[$optionId])) {
            return $this->referrals[$optionId];
        }

        return BrokerReferral::query()
            ->where('insurer_quote_option_id', $optionId)
            ->get();
    }

    private function spoken(string $amount): string
    {
        $scaled = Money::of($amount) ?? $amount;
        $formatted = Money::format($scaled);

        return str_ends_with($scaled, '.00') ? (string) preg_replace('/\.00$/', '', $formatted) : $formatted;
    }

    private function label(string $amount, string $word): string
    {
        $scaled = Money::of($amount) ?? $amount;
        $formatted = Money::format($scaled);
        $spoken = str_ends_with($scaled, '.00') ? (string) preg_replace('/\.00$/', '', $formatted) : $formatted;

        return $spoken.' '.$word.' included';
    }
}
