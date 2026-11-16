<?php

namespace App\Services\EmailIntelligence;

class NullAttachmentScanner
{
    /**
     * @return array{status: string, note: string}
     */
    public function scan(string $path): array
    {
        return [
            'status' => 'not_configured',
            'note' => 'No malware scanner is configured. The file was accepted only after type and size checks, and it is not executed.',
        ];
    }
}
