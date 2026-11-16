<?php

namespace App\Services\Commercial;

use App\Enums\RuleKind;
use App\Enums\RuleStatus;
use App\Models\CommercialRule;
use Illuminate\Support\Collection;

class RuleValidator
{
    /**
     * @return list<string>
     */
    public function conflicts(CommercialRule $rule): array
    {
        $others = CommercialRule::query()
            ->where('brand_id', $rule->brand_id)
            ->where('kind', $rule->kind)
            ->where('family_id', '!=', $rule->family_id)
            ->whereIn('status', [RuleStatus::Published, RuleStatus::Approved, RuleStatus::PendingApproval])
            ->get();

        $messages = [];

        foreach ($others as $other) {
            if (! $this->datesOverlap($rule, $other) || ! $this->scopesOverlap($rule, $other)) {
                continue;
            }

            if ($rule->allows_override && ($this->moreSpecific($rule, $other) || $this->moreSpecific($other, $rule))) {
                continue;
            }

            $messages[] = '“'.$rule->name.'” overlaps “'.$other->name.'”. '.$this->overlapReason($rule);
        }

        return $messages;
    }

    public function datesOverlap(CommercialRule $left, CommercialRule $right): bool
    {
        $leftStart = $left->effective_from?->toDateString() ?? '0001-01-01';
        $leftEnd = $left->effective_until?->toDateString() ?? '9999-12-31';
        $rightStart = $right->effective_from?->toDateString() ?? '0001-01-01';
        $rightEnd = $right->effective_until?->toDateString() ?? '9999-12-31';

        return $leftStart <= $rightEnd && $rightStart <= $leftEnd;
    }

    public function scopesOverlap(CommercialRule $left, CommercialRule $right): bool
    {
        foreach (['product_id', 'insurer_id', 'scheme_id', 'channel', 'transaction_type', 'risk_category'] as $dimension) {
            $a = $left->getAttribute($dimension);
            $b = $right->getAttribute($dimension);

            if ($a !== null && $b !== null && (string) $a !== (string) $b) {
                return false;
            }
        }

        if ($left->kind === RuleKind::Postcode) {
            return PostcodePattern::overlaps(
                (string) $left->postcode_scope,
                (string) $left->postcode_pattern,
                (string) $right->postcode_scope,
                (string) $right->postcode_pattern,
            );
        }

        if ($this->isNumeric($left->kind)) {
            return $this->rangesOverlap($left, $right);
        }

        return true;
    }

    public function moreSpecific(CommercialRule $candidate, CommercialRule $broader): bool
    {
        $narrower = false;

        foreach (['product_id', 'insurer_id', 'scheme_id', 'channel', 'transaction_type', 'risk_category'] as $dimension) {
            $specific = $candidate->getAttribute($dimension);
            $general = $broader->getAttribute($dimension);

            if ($general !== null && (string) $specific !== (string) $general) {
                return false;
            }

            if ($specific !== null && $general === null) {
                $narrower = true;
            }
        }

        if ($candidate->kind === RuleKind::Postcode && $broader->kind === RuleKind::Postcode) {
            if (! PostcodePattern::overlaps((string) $candidate->postcode_scope, (string) $candidate->postcode_pattern, (string) $broader->postcode_scope, (string) $broader->postcode_pattern)) {
                return false;
            }

            if (PostcodePattern::rank((string) $candidate->postcode_scope) > PostcodePattern::rank((string) $broader->postcode_scope)) {
                $narrower = true;
            }
        }

        return $narrower;
    }

    public function specificity(CommercialRule $rule): int
    {
        return ($rule->scheme_id ? 16 : 0)
            + ($rule->insurer_id ? 8 : 0)
            + ($rule->product_id ? 4 : 0)
            + ($rule->channel ? 2 : 0)
            + ($rule->transaction_type ? 1 : 0)
            + ($rule->risk_category ? 1 : 0)
            + PostcodePattern::rank((string) $rule->postcode_scope);
    }

    /**
     * @param  Collection<int, CommercialRule>  $matches
     * @return array{winner: ?CommercialRule, conflict: bool, reason: string}
     */
    public function choose(Collection $matches): array
    {
        if ($matches->isEmpty()) {
            return ['winner' => null, 'conflict' => false, 'reason' => 'No published rule matches this sample.'];
        }

        if ($matches->count() === 1) {
            $winner = $matches->first();

            return ['winner' => $winner, 'conflict' => false, 'reason' => $this->winnerReason($winner)];
        }

        $allowsOverride = (bool) $matches->every(fn (CommercialRule $rule): bool => $rule->allows_override);
        $ranked = $matches->sortByDesc(fn (CommercialRule $rule): int => ($this->specificity($rule) * 1000) + $rule->priority)->values();
        $top = $ranked->first();
        $next = $ranked->get(1);

        if (! $allowsOverride || ($top instanceof CommercialRule && $next instanceof CommercialRule && $this->specificity($top) === $this->specificity($next))) {
            return ['winner' => null, 'conflict' => true, 'reason' => 'Overlapping rules of this type are not combined. None is applied.'];
        }

        return ['winner' => $top, 'conflict' => false, 'reason' => $this->winnerReason($top).' It overrides a broader setting.'];
    }

    private function winnerReason(CommercialRule $rule): string
    {
        $scope = $rule->scheme_id ? 'scheme' : ($rule->insurer_id ? 'insurer' : ($rule->product_id ? 'product' : 'brand'));

        return 'Version '.$rule->version.' at '.$scope.' scope applies.';
    }

    private function overlapReason(CommercialRule $rule): string
    {
        if (in_array($rule->kind, RuleCatalogue::discountKinds(), true) || $rule->kind === RuleKind::InsurerFundedDiscount) {
            return 'Discounts are not combined, and a narrower discount does not replace a broader one.';
        }

        return 'Publish a replacement version, or narrow the dates or scope so the rules no longer overlap.';
    }

    private function isNumeric(RuleKind $kind): bool
    {
        return in_array($kind, [RuleKind::VehicleAge, RuleKind::VehicleValue, RuleKind::ReferralThreshold], true);
    }

    private function rangesOverlap(CommercialRule $left, CommercialRule $right): bool
    {
        [$leftMin, $leftMax] = $this->range($left);
        [$rightMin, $rightMax] = $this->range($right);

        return $leftMin <= $rightMax && $rightMin <= $leftMax;
    }

    /**
     * @return array{0: float, 1: float}
     */
    private function range(CommercialRule $rule): array
    {
        $value = (float) $rule->eligibility_value;
        $until = (float) ($rule->eligibility_value_to ?? $rule->eligibility_value);

        return match ($rule->eligibility_operator) {
            'eq' => [$value, $value],
            'gt', 'gte' => [$value, INF],
            'lt', 'lte' => [-INF, $value],
            'between' => [min($value, $until), max($value, $until)],
            default => [-INF, INF],
        };
    }
}
