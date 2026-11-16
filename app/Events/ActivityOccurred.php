<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ActivityOccurred
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public string $brandId,
        public ?string $customerId,
        public string $event,
        public string $description,
        public string $subjectType,
        public string $subjectId,
        public array $properties = [],
        public ?string $causerId = null,
    ) {}
}
