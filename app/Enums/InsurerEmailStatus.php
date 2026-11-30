<?php

namespace App\Enums;

enum InsurerEmailStatus: string
{
    case Draft = 'draft';
    case OpenedInEmailClient = 'opened_in_email_client';
    case Sending = 'sending';
    case Sent = 'sent';
    case AcceptedByMicrosoft365 = 'accepted_by_microsoft_365';
    case TestSubmitted = 'test_submitted';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Received = 'received';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft prepared',
            self::OpenedInEmailClient => 'Opened in email client',
            self::Sending => 'Sending',
            self::Sent => 'Sent',
            self::AcceptedByMicrosoft365 => 'Accepted by Microsoft 365',
            self::TestSubmitted => 'Test submitted',
            self::Failed => 'Failed',
            self::Cancelled => 'Cancelled',
            self::Received => 'Received',
        };
    }
}
