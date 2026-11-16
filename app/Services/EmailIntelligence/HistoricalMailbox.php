<?php

namespace App\Services\EmailIntelligence;

interface HistoricalMailbox
{
    public function key(): string;

    public function name(): string;

    public function available(): bool;

    public function unavailableReason(): string;
}
