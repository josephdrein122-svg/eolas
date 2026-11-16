<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesRequestXml;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Models\Brand;

/**
 * Builds the confirmed getList document for display.
 * The RequestorID value is never placed in the preview.
 */
class MotorListRequestPreview
{
    public function __construct(
        private HostedQuotesSettings $settings,
        private HostedQuotesRequestXml $xml,
        private MotorEnumerationCatalogue $catalogue,
    ) {}

    /**
     * @return array{
     *     operation: string,
     *     parameter: string,
     *     environment: string,
     *     endpoint: string,
     *     product: string,
     *     list_name: string,
     *     requestor_configured: bool,
     *     requestor_setting: ?string,
     *     enumeration_authorised: bool,
     *     external_calls_authorised: bool,
     *     request_document: string,
     *     sent: bool
     * }
     */
    public function forList(Brand $brand, string $listName): array
    {
        $target = $this->catalogue->find($listName);
        $name = $target['vt_name'] ?? $listName;
        $configured = $this->settings->requestorId($brand) !== '';

        return [
            'operation' => 'getList',
            'parameter' => 'requestXML',
            'environment' => $this->settings->environment(),
            'endpoint' => $this->settings->endpoint(),
            'product' => 'Motor',
            'list_name' => $name,
            'requestor_configured' => $configured,
            'requestor_setting' => $this->settings->requestorSetting($brand),
            'enumeration_authorised' => $this->settings->enumerationRetrievalAuthorised(),
            'external_calls_authorised' => $this->settings->externalCallsAuthorised(),
            'request_document' => $this->xml->listByName(
                $configured ? '[configured]' : '[not configured]',
                'Motor',
                $name,
            ),
            'sent' => false,
        ];
    }
}
