<?php

namespace App\Enums;

enum IngestionStatus: string
{
    case Accepted = 'accepted';
    case Processed = 'processed';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Accepted => 'Accepted',
            self::Processed => 'Processed',
            self::Failed => 'Failed',
        };
    }
}
