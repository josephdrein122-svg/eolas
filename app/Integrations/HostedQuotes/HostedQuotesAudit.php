<?php

namespace App\Integrations\HostedQuotes;

use App\Enums\IntegrationProvider;
use App\Models\Brand;
use App\Models\IntegrationAuditEvent;
use Illuminate\Support\Str;

class HostedQuotesAudit
{
    /**
     * @param  array{rating_environment?: string, endpoint_host?: string, branch?: string, branch_transmitted?: bool}  $context
     */
    public function record(
        Brand $brand,
        string $operation,
        string $status,
        string $product,
        ?string $safeMessage = null,
        ?int $durationMs = null,
        ?string $providerCode = null,
        ?string $providerMessage = null,
        ?string $responseXml = null,
        ?string $httpStatus = null,
        array $context = [],
    ): IntegrationAuditEvent {
        $context = array_intersect_key($context, array_flip([
            'rating_environment',
            'endpoint_host',
            'branch',
            'branch_transmitted',
        ]));

        $response = [
            'provider_code' => $providerCode,
            'provider_message' => $providerMessage,
            'http_status' => $httpStatus,
            'response_xml' => $responseXml,
        ];

        if (is_string($safeMessage) && mb_strlen($safeMessage) > 255) {
            $response['error_detail'] = $safeMessage;
            $safeMessage = 'The full provider message is stored in the audit response.';
        }

        return IntegrationAuditEvent::query()->create([
            'provider' => IntegrationProvider::OpenQuote,
            'operation' => $operation,
            'status' => $status,
            'request_meta' => [
                'correlation_id' => (string) Str::uuid(),
                'brand_id' => $brand->id,
                'ogi_product' => $product,
                'environment' => (string) config('integrations.providers.hosted_quotes.environment', 'uat'),
                'redacted' => true,
                ...$context,
            ],
            'response_meta' => $this->redact($response),
            'duration_ms' => $durationMs,
            'error_message' => $safeMessage,
            'occurred_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function redact(array $meta): array
    {
        $encoded = json_encode($meta) ?: '{}';

        foreach (['accounts', 'brands'] as $group) {
            foreach (config('integrations.providers.hosted_quotes.'.$group, []) as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                foreach (['requestor_id', 'broker_reference'] as $key) {
                    $secret = trim((string) ($entry[$key] ?? ''));
                    if ($secret !== '') {
                        $encoded = str_replace($secret, '[withheld]', $encoded);
                    }
                }
            }
        }

        $decoded = json_decode($encoded, true);

        return is_array($decoded) ? $decoded : [];
    }
}
