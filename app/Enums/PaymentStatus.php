<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case NotRequested = 'not_requested';
    case Pending = 'pending';
    case Failed = 'failed';
    case Confirmed = 'confirmed';

    public function label(): string
    {
        return match ($this) {
            self::NotRequested => 'Not requested',
            self::Pending => 'Pending',
            self::Failed => 'Failed',
            self::Confirmed => 'Confirmed',
        };
    }
}
