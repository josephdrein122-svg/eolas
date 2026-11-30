<?php

namespace App\Integrations\OpenGi;

class RefusingOpenGiInterchangeTransport implements OpenGiInterchangeTransport
{
    public function processMessage(string $envelope): string
    {
        throw new OpenGiInterchangeException('Open GI transmission is not authorised.');
    }
}
