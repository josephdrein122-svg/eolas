<?php

namespace App\Services\Commercial;

use App\Enums\RuleKind;
use App\Models\CommercialRule;
use App\Support\Money;

class LocalAdjustment
{
    public function amount(CommercialRule $rule, string $sample): string
    {
        $base = max(0, (float) $sample);
        $value = max(0, (float) $rule->value);
        $raw = $rule->calculation_basis === 'percentage' ? $base * ($value / 100) : $value;

        if ($rule->maximum_amount !== null) {
            $raw = min($raw, (float) $rule->maximum_amount);
        }

        if (in_array($rule->kind, [RuleKind::FixedDiscount, RuleKind::PercentageDiscount, RuleKind::Promotion], true)) {
            $raw = min($raw, $base);
        }

        return number_format($raw, 2, '.', '');
    }

    /**
     * Fixed or percentage amount used by a pricing rule. The insurer premium is not an input that gets stored.
     */
    public function money(string $basis, string $value, string $base): string
    {
        if (in_array($basis, ['percent', 'percentage'], true)) {
            return Money::percentOf($base, $value);
        }

        return Money::of($value) ?? '0.00';
    }

    public function reducedFee(string $fee, CommercialRule $reduction): string
    {
        $amount = (float) $this->amount($reduction, $fee);

        return number_format(max(0, (float) $fee - $amount), 2, '.', '');
    }
}
