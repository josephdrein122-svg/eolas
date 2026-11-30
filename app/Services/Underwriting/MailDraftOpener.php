<?php

namespace App\Services\Underwriting;

use Illuminate\Support\Facades\Process;

class MailDraftOpener
{
    /**
     * Open each draft in the mail app on this computer.
     *
     * A browser allows one mailto link from a click, so the remaining drafts never appear.
     * Opening them from the application process gives the mail app a separate request for each draft.
     *
     * @param  list<string>  $urls
     */
    public function open(array $urls): int
    {
        if (! $this->available()) {
            return 0;
        }

        $opened = 0;

        foreach (array_values($urls) as $index => $url) {
            if ($index > 0) {
                usleep(400000);
            }

            $result = Process::timeout(8)->run(['/usr/bin/open', $url]);

            if ($result->successful()) {
                $opened++;
            }
        }

        return $opened;
    }

    public function available(): bool
    {
        return PHP_OS_FAMILY === 'Darwin' && is_executable('/usr/bin/open');
    }
}
