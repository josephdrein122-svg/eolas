<?php

namespace App\Integrations;

/**
 * Reports whether a live lookup or BROOMS call could be made.
 * It reads configuration only and never sends a request or returns a secret.
 */
class IntegrationReadiness
{
    /**
     * @return array<string, mixed>
     */
    public function report(): array
    {
        return [
            'live_call_made' => false,
            'getaddress' => $this->getAddress(),
            'nvt_vehicle_lookup' => $this->vehicleLookup(),
            'nvt_quote' => $this->quote(),
            'brooms' => $this->brooms(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getAddress(): array
    {
        $enabled = (bool) config('integrations.providers.getaddress.enabled', false);
        $keyConfigured = trim((string) config('integrations.providers.getaddress.api_key', '')) !== '';

        return [
            'enabled' => $enabled,
            'key_configured' => $keyConfigured,
            'authentication' => 'Server-side api-key query parameter. The key is not sent to the browser.',
            'autocomplete_host' => $this->host((string) config('integrations.providers.getaddress.autocomplete_url', '')),
            'retrieve_host' => $this->host((string) config('integrations.providers.getaddress.retrieve_url', '')),
            'ready_for_approved_test' => false,
            'blocked_reason' => 'Address lookup stays switched off until an authorised key is configured and the first test is approved.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function vehicleLookup(): array
    {
        $enabled = (bool) config('integrations.providers.nvt.vehicle_lookup_enabled', false);
        $environment = (string) config('integrations.providers.nvt.environment', 'uat');
        $authenticated = $this->basicAuthConfigured();

        return [
            'enabled' => $enabled,
            'quote_enabled' => (bool) config('integrations.providers.nvt.enabled', false),
            'basic_auth_configured' => $authenticated,
            'vehicle_host' => $this->host((string) config('integrations.providers.nvt.endpoints.'.$environment.'.vehicle', '')),
            'ready_for_approved_test' => false,
            'blocked_reason' => 'Vehicle lookup stays switched off until basic authentication is configured and the first UAT registration is approved.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function quote(): array
    {
        $environment = (string) config('integrations.providers.nvt.environment', 'uat');

        return [
            'enabled' => (bool) config('integrations.providers.nvt.enabled', false),
            'quote_url_configured' => trim((string) config('integrations.providers.nvt.endpoints.'.$environment.'.quote', '')) !== '',
            'ready_for_approved_test' => false,
            'blocked_reason' => 'NewBusinessQuote stays switched off independently of vehicle lookup.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function brooms(): array
    {
        return [
            'enabled' => (bool) config('integrations.providers.brooms.enabled', false),
            'ready_for_approved_test' => false,
            'blocked_reason' => 'create-brooms is generated for review and is not sent while BROOMS is switched off.',
        ];
    }

    private function basicAuthConfigured(): bool
    {
        return trim((string) config('integrations.providers.nvt.username', '')) !== ''
            && trim((string) config('integrations.providers.nvt.password', '')) !== '';
    }

    private function host(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : null;
    }
}
