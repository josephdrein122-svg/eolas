<?php

namespace App\Enums;

enum RenewalStatus: string
{
    case Upcoming = 'upcoming';
    case Invited = 'invited';
    case Quoted = 'quoted';
    case Accepted = 'accepted';
    case Renewed = 'renewed';
    case Declined = 'declined';
    case Lapsed = 'lapsed';

    public function label(): string
    {
        return match ($this) {
            self::Upcoming => 'Upcoming',
            self::Invited => 'Invited',
            self::Quoted => 'Quoted',
            self::Accepted => 'Accepted',
            self::Renewed => 'Renewed',
            self::Declined => 'Declined',
            self::Lapsed => 'Lapsed',
        };
    }
}
