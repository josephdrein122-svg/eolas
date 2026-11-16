<?php

namespace App\Enums;

enum IngestionEventType: string
{
    case Quotation = 'quotation';
    case Customer = 'customer';
    case Payment = 'payment';
    case Policy = 'policy';

    public function label(): string
    {
        return match ($this) {
            self::Quotation => 'Quotation',
            self::Customer => 'Customer',
            self::Payment => 'Payment',
            self::Policy => 'Policy',
        };
    }
}
