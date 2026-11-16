<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Services\EmailIntelligence\HistoricalFolderImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Context;

class ImportHistoricalMailboxCommand extends Command
{
    protected $signature = 'eolas:import-historical-mailbox {--brand=HBR}';

    protected $description = 'Import the configured historical underwriter mailbox for one broker';

    public function handle(HistoricalFolderImporter $mailbox): int
    {
        $brand = Brand::query()->where('code', (string) $this->option('brand'))->first();

        if (! $brand instanceof Brand) {
            $this->error('That broker was not found.');

            return self::FAILURE;
        }

        Context::add('brand_id', $brand->id);
        $counts = $mailbox->import(null);

        $this->info('Discovered '.$counts['discovered'].'. Parsed '.$counts['parsed'].'. Duplicates '.$counts['duplicates'].'. Unsupported '.$counts['unsupported'].'. Errors '.$counts['errors'].'.');

        return self::SUCCESS;
    }
}
