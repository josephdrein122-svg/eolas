<?php

namespace App\Services\EmailIntelligence;

class MailboxCatalogue
{
    /**
     * @return list<HistoricalMailbox>
     */
    public function providers(): array
    {
        return [
            new ManualMailbox,
            new MicrosoftGraphMailbox,
            new GmailMailbox,
        ];
    }
}
