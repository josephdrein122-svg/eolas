<?php

namespace App\Console\Commands;

use App\Services\Underwriting\InsurerMatrixImporter;
use Illuminate\Console\Command;

class ImportInsurerMatrixCommand extends Command
{
    protected $signature = 'insurer-matrix:import';

    protected $description = 'Import the All Sport Private Car insurer matrix for manager review';

    public function handle(InsurerMatrixImporter $importer): int
    {
        $result = $importer->import();

        if ($result['created'] === 0 && $result['rules'] === 0 && $result['skipped'] === 0 && $result['linked'] === 0) {
            $this->error('All Sport was not found, so nothing was imported.');

            return self::FAILURE;
        }

        $this->info('Schemes created: '.$result['created'].'. Linked to an existing insurer: '.$result['linked'].'. Already stored and left unchanged: '.$result['skipped'].'.');
        $this->info('Structured rules created: '.$result['rules'].'. Lead-source rows preserved: '.$result['lead_sources'].'. Workbook notes preserved: '.$result['notes'].'.');
        $this->line('Imported rows stay inactive until a manager reviews them. Existing insurer records were not changed.');

        return self::SUCCESS;
    }
}
