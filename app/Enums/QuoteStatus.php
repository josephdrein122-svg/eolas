<?php

namespace App\Enums;

enum QuoteStatus: string
{
    case Draft = 'draft';
    case Quoted = 'quoted';
    case Referred = 'referred';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Expired = 'expired';
    case Converted = 'converted';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Quoted => 'Quoted',
            self::Referred => 'Referred',
            self::Accepted => 'Accepted',
            self::Declined => 'Declined',
            self::Expired => 'Expired',
            self::Converted => 'Converted',
        };
    }
}
