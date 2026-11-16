<?php

namespace App\Services\EmailIntelligence;

class MicrosoftGraphMailbox implements HistoricalMailbox
{
    public function key(): string
    {
        return 'microsoft_graph';
    }

    public function name(): string
    {
        return 'Microsoft 365';
    }

    public function available(): bool
    {
        return false;
    }

    public function unavailableReason(): string
    {
        return 'Microsoft 365 is not connected. No mailbox credentials have been requested, and no folder is being scanned.';
    }
}
