<?php

namespace App\Jobs;

use App\Services\EmailIntelligence\EmailArchiveImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;

class ProcessEmailImportBatch implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $batchId, public string $brandId) {}

    public function handle(EmailArchiveImporter $importer): void
    {
        Context::add('brand_id', $this->brandId);
        $importer->process($this->batchId);
    }
}
