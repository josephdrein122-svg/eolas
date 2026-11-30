<?php

namespace App\Console\Commands;

use App\Jobs\SyncMicrosoftMailbox;
use App\Models\MicrosoftMailboxConnection;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('mailbox:sync')]
#[Description('Synchronise connected All Sport Microsoft 365 mailboxes')]
class SyncMicrosoftMailboxCommand extends Command
{
    public function handle(): int
    {
        $connections = MicrosoftMailboxConnection::withoutGlobalScopes()
            ->whereIn('status', ['connected', 'error'])
            ->whereNotNull('refresh_token')
            ->get();

        foreach ($connections as $connection) {
            if ($connection->brand?->code !== 'HBR') {
                continue;
            }

            SyncMicrosoftMailbox::dispatch($connection->id);
        }

        $this->info('Mailbox synchronisation queued.');

        return self::SUCCESS;
    }
}
