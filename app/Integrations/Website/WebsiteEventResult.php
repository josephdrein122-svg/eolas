<?php

namespace App\Integrations\Website;

class WebsiteEventResult
{
    public function __construct(
        public bool $sent,
        public bool $disabled,
        public int $attempts,
        public ?int $status,
        public ?string $eventId,
        public ?string $body,
        public ?string $message,
    ) {}

    public static function disabled(string $eventId): self
    {
        return new self(false, true, 0, null, $eventId, null, 'The website sender is disabled. No event was sent.');
    }
}
