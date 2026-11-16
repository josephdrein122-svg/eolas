<?php

namespace App\Integrations\HostedQuotes;

/**
 * Counts SOAP calls made in this process and keeps the HTTP status line.
 * The request document is not stored here.
 */
class HostedQuotesExchange
{
    public int $soapCalls = 0;

    public ?string $httpStatus = null;

    public ?string $requestXml = null;

    public ?string $riskXml = null;

    public ?string $responseXml = null;

    public ?string $soapRequest = null;

    public ?string $soapResponse = null;

    public function quote(string $requestXml, string $riskXml): void
    {
        $this->requestXml = $requestXml;
        $this->riskXml = $riskXml;
    }

    public function response(?string $responseXml): void
    {
        $this->responseXml = $responseXml;
    }

    public function soap(?string $request, ?string $response): void
    {
        $this->soapRequest = $request;
        $this->soapResponse = $response;
    }

    public function sent(): void
    {
        $this->soapCalls++;
    }

    public function status(?string $headers): void
    {
        if (! is_string($headers)) {
            return;
        }

        if (preg_match('/^HTTP\/\S+\s+(\d{3})/m', $headers, $match) === 1) {
            $this->httpStatus = $match[1];
        }
    }
}
