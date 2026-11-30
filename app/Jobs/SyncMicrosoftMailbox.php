<?php

namespace App\Jobs;

use App\Models\MicrosoftMailboxConnection;
use App\Services\Microsoft\Microsoft365MailboxService;
use App\Services\Microsoft\MicrosoftGraphException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncMicrosoftMailbox implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    public function __construct(public string $connectionId) {}

    public function uniqueId(): string
    {
        return $this->connectionId;
    }

    public function handle(Microsoft365MailboxService $mailboxes): void
    {
        $connection = MicrosoftMailboxConnection::withoutGlobalScopes()->find($this->connectionId);

        if (! $connection instanceof MicrosoftMailboxConnection || ! $connection->canSync()) {
            return;
        }

        try {
            $mailboxes->synchronise($connection);
        } catch (MicrosoftGraphException $exception) {
            if ($exception->status === 429) {
                $this->release($exception->retryAfter ?? 60);

                return;
            }

            throw $exception;
        }
    }
}
