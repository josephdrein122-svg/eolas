<?php

namespace App\Services\Commercial;

use App\Enums\RuleAuthority;
use App\Enums\RuleKind;

/**
 * Ownership is fixed by rule type. A manager cannot reclassify a rule to bypass insurer, regulatory or technical authority.
 */
class RuleCatalogue
{
    /**
     * @return array{authority: RuleAuthority, allows_override: bool, needs_compliance: bool, application: string, applies_to_quote: bool, basis: string, group: string}
     */
    public static function definition(RuleKind $kind): array
    {
        return self::all()[$kind->value];
    }

    /**
     * @return array<string, array{authority: RuleAuthority, allows_override: bool, needs_compliance: bool, application: string, applies_to_quote: bool, basis: string, group: string}>
     */
    public static function all(): array
    {
        $fee = [
            'authority' => RuleAuthority::Riviera,
            'allows_override' => true,
            'needs_compliance' => false,
            'application' => 'add_local_fee',
            'applies_to_quote' => true,
            'basis' => 'fixed',
            'group' => 'fee',
        ];

        return [
            RuleKind::BrokerFee->value => $fee,
            RuleKind::AdministrationFee->value => $fee,
            RuleKind::RenewalFee->value => $fee,
            RuleKind::SchemeFee->value => $fee,
            RuleKind::ChannelFee->value => $fee,
            RuleKind::BrokerFeeReduction->value => [
                'authority' => RuleAuthority::Riviera,
                'allows_override' => true,
                'needs_compliance' => false,
                'application' => 'reduce_local_fee',
                'applies_to_quote' => true,
                'basis' => 'percentage',
                'group' => 'fee',
            ],
            RuleKind::FixedDiscount->value => [
                'authority' => RuleAuthority::Riviera,
                'allows_override' => false,
                'needs_compliance' => false,
                'application' => 'local_adjustment',
                'applies_to_quote' => true,
                'basis' => 'fixed',
                'group' => 'discount',
            ],
            RuleKind::PercentageDiscount->value => [
                'authority' => RuleAuthority::Riviera,
                'allows_override' => false,
                'needs_compliance' => false,
                'application' => 'local_adjustment',
                'applies_to_quote' => true,
                'basis' => 'percentage',
                'group' => 'discount',
            ],
            RuleKind::Promotion->value => [
                'authority' => RuleAuthority::Riviera,
                'allows_override' => false,
                'needs_compliance' => false,
                'application' => 'local_adjustment',
                'applies_to_quote' => true,
                'basis' => 'fixed',
                'group' => 'discount',
            ],
            RuleKind::InsurerFundedDiscount->value => [
                'authority' => RuleAuthority::Insurer,
                'allows_override' => false,
                'needs_compliance' => false,
                'application' => 'recorded_not_applied',
                'applies_to_quote' => false,
                'basis' => 'percentage',
                'group' => 'discount',
            ],
            RuleKind::Postcode->value => [
                'authority' => RuleAuthority::Riviera,
                'allows_override' => true,
                'needs_compliance' => true,
                'application' => 'local_eligibility',
                'applies_to_quote' => false,
                'basis' => 'postcode',
                'group' => 'postcode',
            ],
            RuleKind::VehicleAge->value => self::insurerCondition('comparison'),
            RuleKind::VehicleValue->value => self::insurerCondition('comparison'),
            RuleKind::ReferralThreshold->value => self::insurerCondition('comparison'),
            RuleKind::ChannelRestriction->value => [
                'authority' => RuleAuthority::Riviera,
                'allows_override' => true,
                'needs_compliance' => false,
                'application' => 'local_eligibility',
                'applies_to_quote' => false,
                'basis' => 'channel',
                'group' => 'eligibility',
            ],
            RuleKind::ProductAvailability->value => [
                'authority' => RuleAuthority::Riviera,
                'allows_override' => false,
                'needs_compliance' => false,
                'application' => 'local_availability',
                'applies_to_quote' => false,
                'basis' => 'flag',
                'group' => 'availability',
            ],
        ];
    }

    /**
     * @return array{authority: RuleAuthority, allows_override: bool, needs_compliance: bool, application: string, applies_to_quote: bool, basis: string, group: string}
     */
    private static function insurerCondition(string $basis): array
    {
        return [
            'authority' => RuleAuthority::Insurer,
            'allows_override' => true,
            'needs_compliance' => true,
            'application' => 'recorded_not_applied',
            'applies_to_quote' => false,
            'basis' => $basis,
            'group' => 'eligibility',
        ];
    }

    /**
     * @return list<RuleKind>
     */
    public static function discountKinds(): array
    {
        return [RuleKind::FixedDiscount, RuleKind::PercentageDiscount, RuleKind::Promotion];
    }
}
