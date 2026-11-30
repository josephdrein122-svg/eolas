<?php

namespace App\Enums;

enum RecoveryStatus: string
{
    case NewOpportunity = 'new';
    case Assigned = 'assigned';
    case ContactPending = 'contact_pending';
    case Contacted = 'contacted';
    case RequoteRequired = 'requote_required';
    case Requoted = 'requoted';
    case Recovered = 'recovered';
    case NotRecoverable = 'not_recoverable';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::NewOpportunity => 'New opportunity',
            self::Assigned => 'Assigned',
            self::ContactPending => 'Contact pending',
            self::Contacted => 'Contacted',
            self::RequoteRequired => 'Requote required',
            self::Requoted => 'Requoted',
            self::Recovered => 'Recovered',
            self::NotRecoverable => 'Not recoverable',
            self::Closed => 'Closed',
        };
    }

    public function open(): bool
    {
        return ! in_array($this, [self::Recovered, self::NotRecoverable, self::Closed], true);
    }
}
