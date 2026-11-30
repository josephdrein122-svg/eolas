<?php

namespace App\Integrations\OpenGi;

/**
 * Describes the closed branch 0 history report. It does not call Open GI.
 * Prospect retrieval uses export-apm through OpenGiProspectLookup.
 */
class OpenGiHistoryLookup
{
    /**
     * @return array{
     *     branch: string,
     *     read_only: bool,
     *     enabled: bool,
     *     retrieval_operation: null,
     *     searches: list<string>,
     *     wsdl: string,
     *     service: string,
     *     port: string,
     *     operations: list<array{name: string, reason: string}>,
     *     request: string
     * }
     */
    public function report(): array
    {
        return [
            'branch' => '0',
            'read_only' => true,
            'enabled' => config('integrations.providers.open_gi_history.enabled') === true,
            'retrieval_operation' => null,
            'searches' => [],
            'wsdl' => 'https://openinterchange.openecommerce.co.uk/OpenInterchange/OpenInterchange?wsdl',
            'service' => 'OpenInterchange',
            'port' => 'OpenInterchangePort',
            'operations' => [
                [
                    'name' => 'processMessage',
                    'reason' => 'Send to Broker uses create-apm on the interchange branch. Prospect retrieval uses export-apm through the customer lookup, not this report.',
                ],
                [
                    'name' => 'getMessages',
                    'reason' => 'This polls a message queue. It does not search a customer, prospect, or policy, and reading the queue can consume a waiting message.',
                ],
                [
                    'name' => 'inStreamMessage',
                    'reason' => 'This submits XML. No verified read-only action is documented for it.',
                ],
                [
                    'name' => 'xStreamMessage',
                    'reason' => 'This submits XML and has no branch argument. No verified read-only action is documented for it.',
                ],
                [
                    'name' => 'returnResponse',
                    'reason' => 'This returns a response to Open GI. It is not a lookup.',
                ],
            ],
            'request' => 'Ask Open GI for a named read-only branch 0 operation, or a separate reporting or export interface, that retrieves one prospect or policy by broker reference and returns only the stored customer, policy, and vehicle fields. It must not create, update, or delete a record.',
        ];
    }
}
