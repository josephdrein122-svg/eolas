<?php

namespace App\Console\Commands;

use App\Services\Automation\AutomationEngine;
use Illuminate\Console\Command;

class ScanAutomations extends Command
{
    protected $signature = 'automations:scan';

    protected $description = 'Run scheduled automations that are active for each brokerage.';

    public function handle(AutomationEngine $engine): int
    {
        $checked = $engine->scan();
        $this->components->info('Scheduled automations checked '.$checked.' records.');

        return self::SUCCESS;
    }
}
