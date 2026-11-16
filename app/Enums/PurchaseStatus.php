<?php

namespace App\Enums;

enum PurchaseStatus: string
{
    case Quoted = 'quoted';
    case CheckoutCompleted = 'checkout_completed';
    case Abandoned = 'abandoned';

    public function label(): string
    {
        return match ($this) {
            self::Quoted => 'Quoted',
            self::CheckoutCompleted => 'Checkout completed',
            self::Abandoned => 'Abandoned',
        };
    }
}
