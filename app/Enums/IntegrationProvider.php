<?php

namespace App\Enums;

enum IntegrationProvider: string
{
    case Nvt = 'nvt';
    case Brooms = 'brooms';
    case OpenQuote = 'openquote';
    case Gap = 'gap';
    case Wedding = 'wedding';
    case Cycle = 'cycle';
    case RentGuarantee = 'rent_guarantee';

    public function label(): string
    {
        return match ($this) {
            self::Nvt => 'NVT',
            self::Brooms => 'Open GI BROOMS',
            self::OpenQuote => 'Open GI OpenQuote',
            self::Gap => 'GAP',
            self::Wedding => 'Wedding',
            self::Cycle => 'Cycle',
            self::RentGuarantee => 'Rent Guarantee',
        };
    }
}
