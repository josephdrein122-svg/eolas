<?php

namespace App\Integrations;

use App\Enums\IntegrationProvider;

interface IntegrationAdapter
{
    public function provider(): IntegrationProvider;

    public function isLive(): bool;

    /**
     * @return array{connected: bool, live_call_made: bool, provider: string, message: string, mock: array<string, mixed>}
     */
    public function mockStatus(): array;
}
