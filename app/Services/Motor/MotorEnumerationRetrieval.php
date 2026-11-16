<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesAudit;
use App\Integrations\HostedQuotes\HostedQuotesClient;
use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\HostedQuotes\HostedQuotesException;
use App\Integrations\HostedQuotes\HostedQuotesExchange;
use App\Integrations\HostedQuotes\HostedQuotesResponseParser;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Integrations\HostedQuotes\HostedQuotesSingleUsePermit;
use App\Models\Brand;

/**
 * Retrieves Motor list values only when that retrieval is separately authorised.
 * Home rating, Motor rating and NVT submission do not authorise this action.
 */
class MotorEnumerationRetrieval
{
    public function __construct(
        private HostedQuotesSettings $settings,
        private HostedQuotesClient $client,
        private HostedQuotesResponseParser $parser,
        private HostedQuotesEnumerationService $enumerations,
        private HostedQuotesAudit $audit,
        private MotorEnumerationCatalogue $catalogue,
        private HostedQuotesSingleUsePermit $permit,
        private HostedQuotesExchange $exchange,
    ) {}

    /**
     * @return array{called: bool, stored: list<array{requested: string, returned: string, matched_case: bool, count: int}>, reason: ?string}
     */
    public function retrieve(Brand $brand, string $listName): array
    {
        $target = $this->catalogue->find($listName);

        if ($target === null) {
            return [
                'called' => false,
                'stored' => [],
                'reason' => 'That list is not one of the Motor lists named by the schema. No external request was sent.',
            ];
        }

        if (! $this->settings->enumerationRetrievalAuthorised() && ! $this->permit->allowsRetrieval($brand, $target['vt_name'])) {
            $this->audit->record(
                $brand,
                'getList',
                'enumeration_not_authorised',
                'Motor',
                'Motor enumeration retrieval is not authorised. '.$target['vt_name'].' was not requested.',
            );

            return [
                'called' => false,
                'stored' => [],
                'reason' => 'Motor enumeration retrieval is not authorised. No external request was sent.',
            ];
        }

        try {
            $xml = $this->client->getListByName($brand, 'Motor', $target['vt_name']);
            $parsed = $this->parser->parse($xml);
        } catch (HostedQuotesException $exception) {
            $called = $this->exchange->soapCalls > 0;

            if ($called || $exception->providerCode !== null) {
                $this->enumerations->recordProviderFailure(
                    $brand,
                    'Motor',
                    $target['vt_name'],
                    $target['field_path'],
                    $exception->providerMessage ?? $exception->getMessage(),
                    $exception->providerCode,
                );
            }

            return [
                'called' => $called,
                'stored' => [],
                'reason' => $exception->getMessage(),
                'provider_code' => $exception->providerCode,
            ];
        }
        $stored = [];

        foreach ($parsed['lists'] as $list) {
            $returned = $list['ogi_list_name'] !== '' ? $list['ogi_list_name'] : $list['name'];
            $this->enumerations->replaceValues($brand, 'Motor', $returned, $target['field_path'], $list['items'], [
                'abi_list_name' => $list['abi_list_name'],
                'ogi_list_name' => $list['ogi_list_name'],
                'requested_name' => $target['vt_name'],
            ], 'provider');
            $stored[] = [
                'requested' => $target['vt_name'],
                'returned' => $returned,
                'matched_case' => $returned === $target['vt_name'],
                'count' => count($list['items']),
            ];
        }

        return [
            'called' => true,
            'stored' => $stored,
            'reason' => $stored === []
                ? $target['vt_name'].' returned no list values.'
                : null,
        ];
    }
}
