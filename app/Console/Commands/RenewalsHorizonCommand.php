<?php

namespace App\Console\Commands;

use App\Services\Insurance\RenewalHorizon;
use Illuminate\Console\Command;

class RenewalsHorizonCommand extends Command
{
    protected $signature = 'renewals:horizon';

    protected $description = 'Open upcoming renewal records for live policies inside the configured horizon';

    public function handle(RenewalHorizon $horizon): int
    {
        $created = $horizon->openUpcoming();

        $this->info("Upcoming renewal records created: {$created}.");

        return self::SUCCESS;
    }
}
