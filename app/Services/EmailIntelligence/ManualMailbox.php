<?php

namespace App\Services\EmailIntelligence;

class ManualMailbox implements HistoricalMailbox
{
    public function key(): string
    {
        return 'manual';
    }

    public function name(): string
    {
        return 'Manually imported files';
    }

    public function available(): bool
    {
        return true;
    }

    public function unavailableReason(): string
    {
        return 'A reviewer can import one selected message, or the sanitised sample set.';
    }
}
