<?php

namespace App\Services\Microsoft;

use RuntimeException;

class MicrosoftGraphException extends RuntimeException
{
    public function __construct(
        string $safeMessage,
        public readonly int $status = 0,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($safeMessage);
    }
}
