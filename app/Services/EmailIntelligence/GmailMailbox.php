<?php

namespace App\Services\EmailIntelligence;

class GmailMailbox implements HistoricalMailbox
{
    public function key(): string
    {
        return 'gmail';
    }

    public function name(): string
    {
        return 'Gmail';
    }

    public function available(): bool
    {
        return false;
    }

    public function unavailableReason(): string
    {
        return 'Gmail is not connected. No mailbox credentials have been requested, and no folder is being scanned.';
    }
}
