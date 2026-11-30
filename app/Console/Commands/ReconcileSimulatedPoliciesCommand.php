<?php

namespace App\Console\Commands;

use App\Services\Quotes\SimulatedPolicyIssuer;
use Illuminate\Console\Command;

class ReconcileSimulatedPoliciesCommand extends Command
{
    protected $signature = 'policies:reconcile-simulated';

    protected $description = 'Create missing demonstration policies for verified successful simulated payments';

    public function handle(SimulatedPolicyIssuer $policies): int
    {
        if (! $policies->allowed()) {
            $this->error('Demonstration policies stay off unless this environment is explicitly authorised.');

            return self::FAILURE;
        }

        $created = $policies->reconcile();
        $this->info('Created '.$created.' demonstration policies. Existing policy records were left unchanged.');

        return self::SUCCESS;
    }
}
