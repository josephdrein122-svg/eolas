<?php

namespace App\Integrations;

use App\Enums\IntegrationProvider;

abstract class AbstractIntegrationAdapter implements IntegrationAdapter
{
    public function isLive(): bool
    {
        return false;
    }

    public function mockStatus(): array
    {
        return [
            'connected' => false,
            'live_call_made' => false,
            'provider' => $this->provider()->value,
            'message' => $this->provider()->label().' is not connected. No external request has been sent.',
            'mock' => [
                'environment' => (string) config('app.env'),
                'operation' => 'status',
                'reference' => 'MOCK-'.$this->provider()->value,
            ],
        ];
    }

    abstract public function provider(): IntegrationProvider;
}
