<?php

namespace App\Integrations\OpenGi;

interface OpenGiExportCaller
{
    public function processMessage(string $xml, string $branch): string;
}
