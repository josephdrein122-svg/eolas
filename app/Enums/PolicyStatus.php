<?php

namespace App\Enums;

enum PolicyStatus: string
{
    case Pending = 'pending';
    case Live = 'live';
    case Simulated = 'simulated';
    case Lapsed = 'lapsed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Live => 'Live',
            self::Simulated => 'Active',
            self::Lapsed => 'Lapsed',
            self::Cancelled => 'Cancelled',
        };
    }
}
