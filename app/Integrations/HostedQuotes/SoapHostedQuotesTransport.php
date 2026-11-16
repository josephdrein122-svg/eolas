<?php

namespace App\Integrations\HostedQuotes;

use SoapClient;
use SoapFault;

/**
 * Passes inner XML as SOAP strings. PHP builds the envelope from the WSDL,
 * including its target namespace. This class is not constructed for a call
 * unless external calls are authorised.
 */
class SoapHostedQuotesTransport implements HostedQuotesTransport
{
    public function __construct(
        private HostedQuotesExchange $exchange,
        private HostedQuotesSingleUsePermit $permit,
        private HostedQuotesMotorQuotePermit $quotePermit,
    ) {}

    public function call(string $operation, array $parameters): string
    {
        $this->assertStringParameters($parameters);
        $soap = $this->client();

        try {
            $this->exchange->sent();
            $result = $soap->__soapCall($operation, [$parameters]);
            $this->exchange->status($this->headers($soap));
            $this->rememberEnvelope($soap);
        } catch (SoapFault $fault) {
            $this->exchange->status($this->headers($soap));
            $this->rememberEnvelope($soap);

            throw HostedQuotesException::soap($fault);
        }

        return $this->xml($result);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function assertStringParameters(array $parameters): void
    {
        foreach ($parameters as $name => $value) {
            if (! is_string($value)) {
                throw new HostedQuotesException('invalid_parameter', 'Hosted eQuotes '.$name.' must be sent as a string.');
            }
        }
    }

    private function client(): SoapClient
    {
        $settings = app(HostedQuotesSettings::class);
        $wsdl = $settings->wsdl();
        $endpoint = $settings->endpoint();

        if ($wsdl === '' || $endpoint === '') {
            throw new HostedQuotesException('not_configured', 'The Hosted eQuotes address is not configured. No request was sent.');
        }

        return new SoapClient($wsdl, [
            'location' => $endpoint,
            'connection_timeout' => max(1, (int) config('integrations.providers.hosted_quotes.timeout_seconds', 20)),
            'exceptions' => true,
            'trace' => $this->permit->consumed() || $this->quotePermit->consumed(),
            'cache_wsdl' => WSDL_CACHE_BOTH,
        ]);
    }

    private function headers(SoapClient $soap): ?string
    {
        if (! $this->permit->consumed() && ! $this->quotePermit->consumed()) {
            return null;
        }

        $headers = $soap->__getLastResponseHeaders();

        return is_string($headers) ? $headers : null;
    }

    private function rememberEnvelope(SoapClient $soap): void
    {
        if (! $this->permit->consumed() && ! $this->quotePermit->consumed()) {
            return;
        }

        $request = $soap->__getLastRequest();
        $response = $soap->__getLastResponse();
        $redactor = app(OpenGiDiagnosticRedactor::class);
        $this->exchange->soap(
            is_string($request) ? $redactor->secrets($request) : null,
            is_string($response) ? $redactor->secrets($response) : null,
        );
    }

    private function xml(mixed $result): string
    {
        if (is_string($result)) {
            return $result;
        }

        if (is_object($result)) {
            foreach (get_object_vars($result) as $value) {
                if (is_string($value)) {
                    return $value;
                }
            }
        }

        throw HostedQuotesException::invalidXml();
    }
}
