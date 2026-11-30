<?php

namespace App\Enums;

enum QuoteWorkflowState: string
{
    case Draft = 'draft';
    case ReadyForRating = 'ready_for_rating';
    case Rated = 'rated';
    case QuoteSelected = 'quote_selected';
    case BrokerTransferSimulated = 'broker_transfer_simulated';
    case BrokerHandoffNoInsurer = 'broker_handoff_no_insurer';
    case PurchasePending = 'purchase_pending';
    case PurchaseSimulated = 'purchase_simulated';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::ReadyForRating => 'Ready for rating',
            self::Rated => 'Rated',
            self::QuoteSelected => 'Quote selected',
            self::BrokerTransferSimulated => 'Broker handoff',
            self::BrokerHandoffNoInsurer => 'Broker handoff — no insurer selected',
            self::PurchasePending => 'Purchase pending',
            self::PurchaseSimulated => 'Payment successful',
        };
    }
}
