<?php

namespace App\Listeners;

use App\Events\ActivityOccurred;
use App\Jobs\RecordActivityJob;

class RecordActivityListener
{
    public function handle(ActivityOccurred $event): void
    {
        RecordActivityJob::dispatch(
            $event->brandId,
            $event->customerId,
            $event->event,
            $event->description,
            $event->subjectType,
            $event->subjectId,
            $event->properties,
            $event->causerId,
        );
    }
}
