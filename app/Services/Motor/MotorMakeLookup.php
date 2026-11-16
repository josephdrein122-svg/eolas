<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesRequestXml;

/**
 * The prepared Vehicle/Make getList. VehicleMake names UQR26 and has no ABI list.
 * Building the document does not send it.
 */
class MotorMakeLookup
{
    public function __construct(private HostedQuotesRequestXml $xml) {}

    /**
     * @return array{question: string, list: string, path: string, operation: string, request: string, sent: bool}
     */
    public function prepared(bool $requestorConfigured): array
    {
        return [
            'question' => 'Make',
            'list' => 'UQR26',
            'path' => 'Vehicle/Make',
            'operation' => 'getList',
            'request' => $this->xml->listByName($requestorConfigured ? '[configured]' : '[not configured]', 'Motor', 'UQR26'),
            'sent' => false,
        ];
    }
}
