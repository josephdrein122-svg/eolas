<?php

namespace App\Integrations\OpenGi;

interface OpenGiInterchangeTransport
{
    public function processMessage(string $envelope): string;
}
