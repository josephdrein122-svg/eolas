<?php

namespace App\Enums;

enum RuleStatus: string
{
    case Draft = 'draft';
    case Validated = 'validated';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Published = 'published';
    case Superseded = 'superseded';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Validated => 'Validated',
            self::PendingApproval => 'Pending approval',
            self::Approved => 'Approved',
            self::Published => 'Published',
            self::Superseded => 'Superseded',
        };
    }
}
