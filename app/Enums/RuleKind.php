<?php

namespace App\Enums;

enum RuleKind: string
{
    case BrokerFee = 'broker_fee';
    case AdministrationFee = 'administration_fee';
    case RenewalFee = 'renewal_fee';
    case SchemeFee = 'scheme_fee';
    case ChannelFee = 'channel_fee';
    case BrokerFeeReduction = 'broker_fee_reduction';
    case FixedDiscount = 'fixed_discount';
    case PercentageDiscount = 'percentage_discount';
    case Promotion = 'promotion';
    case InsurerFundedDiscount = 'insurer_funded_discount';
    case Postcode = 'postcode';
    case VehicleAge = 'vehicle_age';
    case VehicleValue = 'vehicle_value';
    case ReferralThreshold = 'referral_threshold';
    case ChannelRestriction = 'channel_restriction';
    case ProductAvailability = 'product_availability';

    public function label(): string
    {
        return match ($this) {
            self::BrokerFee => 'Broker fee',
            self::AdministrationFee => 'Administration fee',
            self::RenewalFee => 'Renewal fee',
            self::SchemeFee => 'Scheme fee',
            self::ChannelFee => 'Channel fee',
            self::BrokerFeeReduction => 'Broker fee reduction',
            self::FixedDiscount => 'Fixed discount',
            self::PercentageDiscount => 'Percentage discount',
            self::Promotion => 'Promotion',
            self::InsurerFundedDiscount => 'Insurer-funded discount',
            self::Postcode => 'Postcode rule',
            self::VehicleAge => 'Vehicle age',
            self::VehicleValue => 'Vehicle value',
            self::ReferralThreshold => 'Referral threshold',
            self::ChannelRestriction => 'Channel restriction',
            self::ProductAvailability => 'Product availability',
        };
    }
}
