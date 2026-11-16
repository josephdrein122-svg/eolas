<?php

namespace App\Jobs;

use App\Enums\IngestionStatus;
use App\Models\IngestionEvent;
use App\Services\Ingestion\JourneyIngestion;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessIngestionEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public string $eventId) {}

    public function handle(JourneyIngestion $ingestion): void
    {
        $ingestion->process($this->eventId);
    }

    public function failed(?Throwable $exception): void
    {
        $event = IngestionEvent::withoutGlobalScopes()->find($this->eventId);

        if ($event instanceof IngestionEvent && $event->status !== IngestionStatus::Processed) {
            $event->status = IngestionStatus::Failed;
            $event->error_message = 'The import stopped before it finished.';
            $event->save();
        }
    }
}
