<?php

namespace App\Enums;

enum LostReason: string
{
    case Price = 'price';
    case Competitor = 'competitor';
    case Excess = 'excess';
    case Cover = 'cover';
    case Timing = 'timing';
    case Unreachable = 'unreachable';
    case Postponed = 'postponed';
    case NotRequired = 'not_required';
    case Declined = 'declined';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Price => 'Price',
            self::Competitor => 'Competitor',
            self::Excess => 'Excess',
            self::Cover => 'Cover',
            self::Timing => 'Timing',
            self::Unreachable => 'Customer unreachable',
            self::Postponed => 'Customer postponed',
            self::NotRequired => 'Customer no longer requires insurance',
            self::Declined => 'Underwriting declined',
            self::Other => 'Other',
        };
    }

    public function recoverable(): bool
    {
        return ! in_array($this, [self::NotRequired, self::Declined], true);
    }
}
