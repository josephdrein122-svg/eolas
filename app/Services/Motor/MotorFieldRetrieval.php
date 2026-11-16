<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesClient;
use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\HostedQuotes\HostedQuotesException;
use App\Integrations\HostedQuotes\HostedQuotesExchange;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Integrations\HostedQuotes\HostedQuotesSingleUsePermit;
use App\Models\Brand;

/**
 * Runs the approved Riviera UAT Motor field lookups one path at a time.
 * A failure stops the sequence. This class does not call getQuote.
 */
class MotorFieldRetrieval
{
    public function __construct(
        private HostedQuotesClient $client,
        private HostedQuotesSingleUsePermit $permit,
        private HostedQuotesSettings $settings,
        private HostedQuotesEnumerationService $enumerations,
        private HostedQuotesExchange $exchange,
        private MotorAbiFieldRequests $fields,
    ) {}

    /**
     * @param  list<string>|null  $paths
     * @return list<array<string, mixed>>
     */
    public function retrieveApproved(Brand $brand, ?array $paths = null): array
    {
        $results = [];

        foreach ($this->approvedFields($paths) as $field) {
            $path = $field['path'];
            $this->permit->grantRivieraMotorField($this->settings, $path);
            $before = $this->exchange->soapCalls;

            try {
                $xml = $this->client->getListByField($brand, 'Motor', $path);
                $stored = $this->enumerations->storeProviderFieldList($brand, 'Motor', $path, $xml, $this->exchange->httpStatus);
                $results[] = [
                    'path' => $path,
                    'question' => $field['question'],
                    'outcome' => 'success',
                    'http_status' => $this->exchange->httpStatus,
                    'calls' => $this->exchange->soapCalls - $before,
                    'list_name' => $stored['list_name'],
                    'abi_list_name' => $stored['abi_list_name'],
                    'count' => $stored['count'],
                    'abi_count' => $stored['abi_count'],
                    'duplicate_abi' => $stored['duplicate_abi'],
                    'consumed' => $this->permit->consumed(),
                ];
            } catch (HostedQuotesException $exception) {
                if ($this->permit->armed()) {
                    $this->permit->revoke();
                }

                $this->enumerations->recordProviderFailure(
                    $brand,
                    'Motor',
                    'field:'.$path,
                    $path,
                    $exception->providerMessage ?? $exception->getMessage(),
                    $exception->providerCode,
                );

                $results[] = [
                    'path' => $path,
                    'question' => $field['question'],
                    'outcome' => 'failed',
                    'http_status' => $this->exchange->httpStatus,
                    'calls' => $this->exchange->soapCalls - $before,
                    'classification' => $exception->classification,
                    'code' => $exception->providerCode,
                    'message' => $exception->getMessage(),
                    'provider_message' => $exception->providerMessage,
                    'consumed' => $this->permit->consumed(),
                ];

                break;
            }
        }

        return $results;
    }

    /**
     * @param  list<string>|null  $paths
     * @return list<array{question: string, path: string, vt_name: string, abi_list: string}>
     */
    private function approvedFields(?array $paths): array
    {
        $catalogue = [];

        foreach ($this->fields->fields() as $field) {
            $catalogue[$field['path']] = $field;
        }

        $followUp = [];

        foreach ($this->fields->followUp() as $field) {
            $followUp[$field['path']] = $field;
        }

        if ($paths === null) {
            return array_values($catalogue);
        }

        $catalogue = [...$catalogue, ...$followUp];

        $selected = [];

        foreach ($paths as $path) {
            if (! isset($catalogue[$path])) {
                throw new HostedQuotesException('not_authorised', 'That field path is not in the approved Motor lookup list. No request was sent.');
            }

            $selected[] = $catalogue[$path];
        }

        return $selected;
    }

    /**
     * One Vehicle/Owner lookup using a BrokerReference supplied for this call.
     * The configured broker reference is left unchanged.
     *
     * @return array<string, mixed>
     */
    public function retrieveOwnerDiagnostic(Brand $brand, string $brokerReference): array
    {
        $this->permit->grantRivieraOwnerDiagnostic($this->settings, $brokerReference);
        $before = $this->exchange->soapCalls;

        try {
            $xml = $this->client->getListByField($brand, 'Motor', 'Vehicle/Owner');
            $stored = $this->enumerations->storeDiagnosticFieldList($brand, 'Motor', 'Vehicle/Owner', $xml, $this->exchange->httpStatus);

            return [
                'path' => 'Vehicle/Owner',
                'outcome' => 'success',
                'http_status' => $this->exchange->httpStatus,
                'calls' => $this->exchange->soapCalls - $before,
                'list_name' => $stored['list_name'],
                'abi_list_name' => $stored['abi_list_name'],
                'count' => $stored['count'],
                'abi_count' => $stored['abi_count'],
                'values' => $stored['values'],
                'consumed' => $this->permit->consumed(),
                'armed' => $this->permit->armed(),
            ];
        } catch (HostedQuotesException $exception) {
            if ($this->permit->armed()) {
                $this->permit->revoke();
            }

            $this->enumerations->recordProviderFailure(
                $brand,
                'Motor',
                'diagnostic:Vehicle/Owner',
                'Vehicle/Owner',
                $exception->providerMessage ?? $exception->getMessage(),
                $exception->providerCode,
            );

            return [
                'path' => 'Vehicle/Owner',
                'outcome' => 'failed',
                'http_status' => $this->exchange->httpStatus,
                'calls' => $this->exchange->soapCalls - $before,
                'classification' => $exception->classification,
                'code' => $exception->providerCode,
                'message' => $exception->getMessage(),
                'provider_message' => $exception->providerMessage,
                'consumed' => $this->permit->consumed(),
                'armed' => $this->permit->armed(),
            ];
        }
    }
}
