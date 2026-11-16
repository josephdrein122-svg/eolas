<?php

namespace App\Enums;

enum AiProposedActionStatus: string
{
    case Refused = 'refused';
    case Proposed = 'proposed';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Refused => 'Refused',
            self::Proposed => 'Proposed',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
        };
    }
}
