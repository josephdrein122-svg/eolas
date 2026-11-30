<?php

namespace App\Console;

use Illuminate\Foundation\Console\ServeCommand as FrameworkServeCommand;

/**
 * The PHP process that accepts uploads is started separately from `artisan serve`.
 * Limits have to be set on that process, or a multi-megabyte IPID is refused at 2MB.
 */
class ServeCommand extends FrameworkServeCommand
{
    /**
     * @return list<string>
     */
    protected function serverCommand(): array
    {
        $command = parent::serverCommand();

        array_splice($command, 1, 0, [
            '-d', 'upload_max_filesize=20M',
            '-d', 'post_max_size=32M',
        ]);

        return $command;
    }
}
