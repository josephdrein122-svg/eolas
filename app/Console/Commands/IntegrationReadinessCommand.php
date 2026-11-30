<?php

namespace App\Console\Commands;

use App\Integrations\IntegrationReadiness;
use App\Integrations\OpenGi\OpenGiInterchangeService;
use Illuminate\Console\Command;

class IntegrationReadinessCommand extends Command
{
    protected $signature = 'integrations:readiness';

    protected $description = 'Show whether lookup and BROOMS services are ready for an approved test, without calling them';

    public function handle(IntegrationReadiness $readiness, OpenGiInterchangeService $interchange): int
    {
        $report = $readiness->report();

        foreach (['getaddress', 'nvt_vehicle_lookup', 'nvt_quote', 'brooms'] as $service) {
            $item = $report[$service];
            $this->line($service);
            $this->line('  enabled: '.($item['enabled'] ? 'yes' : 'no'));
            $this->line('  ready for approved test: '.($item['ready_for_approved_test'] ? 'yes' : 'no'));
            $this->line('  '.$item['blocked_reason']);
        }

        $transfer = $interchange->readiness();
        $this->line('open_gi_interchange');
        $this->line('  ready for authorised test: '.($transfer['ready'] ? 'yes' : 'no'));
        foreach ($transfer['blockers'] as $blocker) {
            $this->line('  '.$blocker);
        }
        $this->line('live call made: no');

        return self::SUCCESS;
    }
}
