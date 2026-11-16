<?php

namespace App\Logging;

use App\Support\Redactor;
use Monolog\LogRecord;

class RedactSensitiveProcessor
{
    public function __invoke(mixed $logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            $handler->pushProcessor(function (LogRecord $record): LogRecord {
                return $record->with(
                    context: Redactor::scrub($record->context),
                    extra: Redactor::scrub($record->extra),
                );
            });
        }
    }
}
