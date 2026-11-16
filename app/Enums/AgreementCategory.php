<?php

namespace App\Enums;

enum AgreementCategory: string
{
    case InsurerFundedDiscount = 'insurer_funded_discount';
    case BrokerFundedDiscount = 'broker_funded_discount';
    case EnhancedCommission = 'enhanced_commission';
    case NegotiatedTerms = 'negotiated_terms';
    case Promotion = 'promotion';
    case OneOffException = 'one_off_exception';

    public function label(): string
    {
        return match ($this) {
            self::InsurerFundedDiscount => 'Insurer-funded discount',
            self::BrokerFundedDiscount => 'Broker-funded discount',
            self::EnhancedCommission => 'Enhanced commission',
            self::NegotiatedTerms => 'Negotiated scheme terms',
            self::Promotion => 'Promotional campaign',
            self::OneOffException => 'One-off exception',
        };
    }
}
