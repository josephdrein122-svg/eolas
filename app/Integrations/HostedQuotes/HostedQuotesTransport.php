<?php

namespace App\Integrations\HostedQuotes;

interface HostedQuotesTransport
{
    /**
     * @param  array<string, string>  $parameters
     */
    public function call(string $operation, array $parameters): string;
}
