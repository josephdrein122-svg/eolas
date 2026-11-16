<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\EmailIntelligence\HistoricalFolderImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;

class ImportHistoricalMailbox implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public string $brandId, public ?string $userId) {}

    public function handle(HistoricalFolderImporter $mailbox): void
    {
        Context::add('brand_id', $this->brandId);
        $actor = $this->userId === null ? null : User::query()->find($this->userId);
        $mailbox->import($actor instanceof User ? $actor : null);
    }
}
