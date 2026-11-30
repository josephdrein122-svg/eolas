<?php

namespace App\Integrations\OpenGi;

use SoapClient;

/**
 * Sends the verified export-apm processMessage call.
 * It refuses every other calculation, including create-apm.
 */
class OpenGiExportSoapCaller implements OpenGiExportCaller
{
    private const WSDL = 'https://openinterchange.openecommerce.co.uk/OpenInterchange/OpenInterchange?wsdl';

    public function processMessage(string $xml, string $branch): string
    {
        if (app()->runningUnitTests()) {
            throw new OpenGiInterchangeException('Open GI lookup cannot run during tests.');
        }

        if (! in_array($branch, ['0', '1'], true)) {
            throw new OpenGiInterchangeException('Open GI lookup branch is not configured.');
        }

        if (! str_contains($xml, '<Char20.1>export-apm</Char20.1>') || str_contains($xml, 'create-apm') || str_contains($xml, 'create-brooms')) {
            throw new OpenGiInterchangeException('The lookup client can only submit export-apm.');
        }

        if (! str_contains($xml, '<branch>'.$branch.'</branch>')) {
            throw new OpenGiInterchangeException('The lookup branch does not match the request.');
        }

        $config = config('integrations.providers.open_gi_interchange', []);
        $marsReference = (string) ($config['mars_reference'] ?? '');
        $bNumber = (string) ($config['b_number'] ?? '');
        $licenceKey = (string) ($config['licence_key'] ?? '');

        if ($marsReference === '' || $bNumber === '' || $licenceKey === '') {
            throw new OpenGiInterchangeException('Open GI credentials are not configured.');
        }

        $client = new SoapClient(self::WSDL, [
            'exceptions' => true,
            'trace' => false,
            'cache_wsdl' => WSDL_CACHE_NONE,
            'connection_timeout' => 15,
            'soap_version' => SOAP_1_1,
        ]);

        $response = $client->__soapCall('processMessage', [[
            'messageType' => 'OICXS',
            'branch' => $branch,
            'marsReference' => $marsReference,
            'bNumber' => $bNumber,
            'licenceKey' => $licenceKey,
            'xmlSubmission' => $xml,
            'timeout' => 30,
        ]]);

        return $this->extractReturn($this->normalise($response));
    }

    private function normalise(mixed $response): mixed
    {
        if (is_string($response)) {
            return $response;
        }

        return json_decode(json_encode($response, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    private function extractReturn(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (! is_array($value)) {
            return '';
        }

        if (isset($value['return']) && is_string($value['return'])) {
            return $value['return'];
        }

        foreach ($value as $item) {
            $found = $this->extractReturn($item);

            if ($found !== '') {
                return $found;
            }
        }

        return '';
    }
}
