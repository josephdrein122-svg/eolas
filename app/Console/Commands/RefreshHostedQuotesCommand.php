<?php

namespace App\Console\Commands;

use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Models\Brand;
use Illuminate\Console\Command;

class RefreshHostedQuotesCommand extends Command
{
    protected $signature = 'hosted-quotes:refresh';

    protected $description = 'Keep stored Hosted eQuotes lists without contacting Open GI';

    public function handle(HostedQuotesEnumerationService $enumerations): int
    {
        $brands = Brand::query()->whereIn('code', ['RIV', 'HBR', 'G2I'])->get();

        foreach ($brands as $brand) {
            $enumerations->scheduledRefresh($brand);
        }

        $this->info('Hosted eQuotes refresh did not contact Open GI.');

        return self::SUCCESS;
    }
}
