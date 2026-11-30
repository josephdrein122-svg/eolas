<?php

namespace App\Services\Commercial;

use App\Enums\RuleKind;
use App\Enums\RuleStatus;
use App\Models\CommercialRule;
use App\Models\InsurerAvailability;
use Illuminate\Support\Collection;

class RuleResolver
{
    /** @var array<string, Collection<int, CommercialRule>> */
    private array $publishedByBrand = [];

    /** @var array<string, Collection<int, InsurerAvailability>> */
    private array $availabilityByInsurer = [];

    private bool $remembered = false;

    public function __construct(
        private RuleValidator $validator,
        private LocalAdjustment $adjustment,
    ) {}

    public function rememberBrand(string $brandId): void
    {
        $this->remembered = true;
        $this->published($brandId);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolve(RuleContext $context): array
    {
        $rules = ($this->remembered
            ? $this->published($context->brandId)
            : CommercialRule::query()
                ->where('brand_id', $context->brandId)
                ->where('status', RuleStatus::Published)
                ->get())
            ->filter(fn (CommercialRule $rule): bool => $rule->isCurrentOn($context->date()) && $this->scopeMatches($rule, $context));

        $fees = [];
        $conflicts = [];

        foreach ([RuleKind::BrokerFee, RuleKind::AdministrationFee, RuleKind::RenewalFee, RuleKind::SchemeFee, RuleKind::ChannelFee] as $kind) {
            $choice = $this->validator->choose($rules->where('kind', $kind)->values());

            if ($choice['conflict']) {
                $conflicts[] = $kind->label().': '.$choice['reason'];

                continue;
            }

            if ($choice['winner'] instanceof CommercialRule) {
                $fees[$kind->value] = $this->line($choice['winner'], $this->adjustment->amount($choice['winner'], '1.00'), $choice['reason']);
                $fees[$kind->value]['amount'] = number_format((float) $choice['winner']->value, 2, '.', '');
            }
        }

        $reduction = $this->validator->choose($rules->where('kind', RuleKind::BrokerFeeReduction)->values());

        if ($reduction['conflict']) {
            $conflicts[] = 'Broker fee reduction: '.$reduction['reason'];
        } elseif ($reduction['winner'] instanceof CommercialRule && isset($fees[RuleKind::BrokerFee->value])) {
            $original = $fees[RuleKind::BrokerFee->value]['amount'];
            $fees[RuleKind::BrokerFee->value]['amount'] = $this->adjustment->reducedFee($original, $reduction['winner']);
            $fees[RuleKind::BrokerFee->value]['reason'] .= ' A published broker-fee reduction was applied to the local fee only.';
        }

        $discountRules = $rules->filter(fn (CommercialRule $rule): bool => in_array($rule->kind, RuleCatalogue::discountKinds(), true))->values();
        $discountChoice = $this->validator->choose($discountRules);
        $discount = null;

        if ($discountChoice['conflict']) {
            $conflicts[] = 'Discount: '.$discountChoice['reason'];
        } elseif ($discountChoice['winner'] instanceof CommercialRule && $discountChoice['winner']->applies_to_quote) {
            $winner = $discountChoice['winner'];
            $discount = $this->line($winner, $this->adjustment->amount($winner, $context->sampleAmount), $discountChoice['reason'].' The insurer premium is unchanged.');
        }

        $recorded = $rules
            ->filter(fn (CommercialRule $rule): bool => ! $rule->applies_to_quote && $rule->kind === RuleKind::InsurerFundedDiscount)
            ->map(fn (CommercialRule $rule): array => $this->line($rule, null, 'Recorded only. An insurer-funded discount is not deducted from an NVT premium.'))
            ->values()
            ->all();

        $eligibility = $this->decisions($rules, $context, $conflicts);
        $availability = $this->availability($context);
        $version = $this->version($rules);

        return [
            'version' => $version,
            'fees' => array_values($fees),
            'discount' => $discount,
            'recorded' => $recorded,
            'eligibility' => $eligibility,
            'availability' => $availability,
            'conflicts' => $conflicts,
            'insurer_premium_changed' => false,
        ];
    }

    private function scopeMatches(CommercialRule $rule, RuleContext $context): bool
    {
        if ($rule->product_id !== null && $rule->product_id !== $context->productId) {
            return false;
        }

        if ($rule->insurer_id !== null && $rule->insurer_id !== $context->insurerId) {
            return false;
        }

        if ($rule->scheme_id !== null && $rule->scheme_id !== $context->schemeId) {
            return false;
        }

        if ($rule->channel !== null && $rule->channel !== $context->channel) {
            return false;
        }

        if ($rule->transaction_type !== null && $rule->transaction_type !== $context->transactionType) {
            return false;
        }

        if ($rule->risk_category !== null && $rule->risk_category !== $context->riskCategory) {
            return false;
        }

        if ($rule->kind === RuleKind::Postcode) {
            return $context->postcode !== null && PostcodePattern::matches((string) $rule->postcode_scope, (string) $rule->postcode_pattern, $context->postcode);
        }

        if ($rule->kind === RuleKind::VehicleAge) {
            return $this->numberMatches($rule, $context->vehicleAge);
        }

        if ($rule->kind === RuleKind::VehicleValue) {
            return $this->numberMatches($rule, $context->vehicleValue);
        }

        if ($rule->kind === RuleKind::ReferralThreshold) {
            return $this->numberMatches($rule, $context->referralAmount);
        }

        return true;
    }

    private function numberMatches(CommercialRule $rule, int|float|null $actual): bool
    {
        if ($actual === null) {
            return false;
        }

        $value = (float) $rule->eligibility_value;
        $until = (float) ($rule->eligibility_value_to ?? $value);

        return match ($rule->eligibility_operator) {
            'eq' => (float) $actual === $value,
            'gt' => (float) $actual > $value,
            'gte' => (float) $actual >= $value,
            'lt' => (float) $actual < $value,
            'lte' => (float) $actual <= $value,
            'between' => (float) $actual >= min($value, $until) && (float) $actual <= max($value, $until),
            default => false,
        };
    }

    /**
     * @param  Collection<int, CommercialRule>  $rules
     * @param  list<string>  $conflicts
     * @return list<array<string, mixed>>
     */
    private function decisions(Collection $rules, RuleContext $context, array &$conflicts): array
    {
        $decisions = [];

        foreach ([RuleKind::Postcode, RuleKind::VehicleAge, RuleKind::VehicleValue, RuleKind::ReferralThreshold, RuleKind::ChannelRestriction, RuleKind::ProductAvailability] as $kind) {
            $choice = $this->validator->choose($rules->where('kind', $kind)->values());

            if ($choice['conflict']) {
                $conflicts[] = $kind->label().': '.$choice['reason'];

                continue;
            }

            if (! $choice['winner'] instanceof CommercialRule) {
                continue;
            }

            $winner = $choice['winner'];
            $reason = $choice['reason'];

            if (! $winner->applies_to_quote) {
                $reason .= ' This does not change the insurer premium or an issued policy.';
            }

            $decisions[] = $this->line($winner, null, $reason) + ['outcome' => $winner->outcome];
        }

        if ($context->postcode === null) {
            $decisions[] = ['name' => 'Postcode', 'reason' => 'No postcode was entered, so no postcode outcome was decided.', 'amount' => null, 'version' => null, 'outcome' => null, 'applies_to_quote' => false];
        }

        return $decisions;
    }

    /**
     * @return array<string, mixed>
     */
    private function availability(RuleContext $context): array
    {
        if ($context->productId === null || $context->insurerId === null) {
            return ['state' => 'unknown', 'reason' => 'Choose a product and insurer to preview local availability.'];
        }

        $key = $context->productId.'|'.$context->insurerId;
        $rows = $this->remembered && isset($this->availabilityByInsurer[$key])
            ? $this->availabilityByInsurer[$key]
            : InsurerAvailability::query()
                ->where('product_id', $context->productId)
                ->where('insurer_id', $context->insurerId)
                ->latest()
                ->get();

        if ($this->remembered) {
            $this->availabilityByInsurer[$key] = $rows;
        }
        $specific = $rows->first(fn (InsurerAvailability $row): bool => $row->scheme_id !== null && $row->scheme_id === $context->schemeId);
        $general = $rows->first(fn (InsurerAvailability $row): bool => $row->scheme_id === null);
        $current = $specific ?? $general;

        if (! $current instanceof InsurerAvailability) {
            return ['state' => 'enabled', 'reason' => 'No local suspension is stored. A price appears only when the provider returns one. NVT has not been changed.'];
        }

        return [
            'state' => $current->new_business_enabled ? 'enabled' : 'suspended',
            'reason' => $current->reason.' This is an Eòlas new-business control. Existing policies stay in force.',
        ];
    }

    /**
     * @param  Collection<int, CommercialRule>  $rules
     */
    private function version(Collection $rules): string
    {
        if ($rules->isEmpty()) {
            return 'none';
        }

        $parts = $rules
            ->sortBy('family_id')
            ->map(fn (CommercialRule $rule): string => $rule->family_id.':'.$rule->version)
            ->implode('|');

        return substr(hash('sha256', $parts), 0, 16);
    }

    /**
     * @return array<string, mixed>
     */
    private function line(CommercialRule $rule, ?string $amount, string $reason): array
    {
        return [
            'id' => $rule->id,
            'family_id' => $rule->family_id,
            'name' => $rule->name,
            'kind' => $rule->kind->value,
            'version' => $rule->version,
            'authority' => $rule->authority->value,
            'amount' => $amount,
            'outcome' => $rule->outcome,
            'applies_to_quote' => $rule->applies_to_quote,
            'reason' => $reason,
        ];
    }

    /**
     * @return Collection<int, CommercialRule>
     */
    private function published(string $brandId): Collection
    {
        if (! isset($this->publishedByBrand[$brandId])) {
            $this->publishedByBrand[$brandId] = CommercialRule::query()
                ->where('brand_id', $brandId)
                ->where('status', RuleStatus::Published)
                ->get();
        }

        return $this->publishedByBrand[$brandId];
    }
}
