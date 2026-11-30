<?php

namespace App\Console\Commands;

use App\Models\MicrosoftMailboxConnection;
use App\Services\Microsoft\MailboxReplyFiler;
use App\Services\Microsoft\Microsoft365MailboxService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('mailbox:rematch')]
#[Description('File stored All Sport mailbox messages whose subjects name a quotation and insurer')]
class RematchMailboxMessages extends Command
{
    public function handle(MailboxReplyFiler $filer, Microsoft365MailboxService $mailboxes): int
    {
        $connections = MicrosoftMailboxConnection::withoutGlobalScopes()
            ->with('brand')
            ->where('status', 'connected')
            ->get();
        $filed = 0;

        foreach ($connections as $connection) {
            if ($connection->brand?->code !== 'HBR') {
                continue;
            }

            $filed += $filer->reprocessStored($connection, $mailboxes);
        }

        $this->info('Filed '.$filed.' mailbox messages from their subjects. No email was sent.');

        return self::SUCCESS;
    }
}
