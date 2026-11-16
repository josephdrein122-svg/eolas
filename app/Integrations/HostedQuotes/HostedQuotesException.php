<?php

namespace App\Integrations\HostedQuotes;

use RuntimeException;
use SoapFault;

class HostedQuotesException extends RuntimeException
{
    public function __construct(
        public readonly string $classification,
        string $message,
        public readonly ?string $providerCode = null,
        public readonly bool $retryable = false,
        public readonly ?string $providerMessage = null,
    ) {
        parent::__construct($message);
    }

    public static function notAuthorised(): self
    {
        return new self('not_authorised', 'External Open GI calls are not authorised. No request was sent.');
    }

    public static function quoteNotAuthorised(): self
    {
        return new self('quote_not_authorised', 'Home quotation is not authorised. No HostedQuotes request was sent.');
    }

    public static function brokerReferenceMissing(): self
    {
        return new self('broker_reference_missing', 'No BrokerReference is configured for this broker. None was invented.');
    }

    public static function requestorMissing(): self
    {
        return new self('requestor_missing', 'No RequestorID is configured for this broker.');
    }

    public static function quoteIdUnverified(): self
    {
        return new self('quote_id_unverified', 'The guide sample Quote Id is 99 and its description is truncated. No identifier was created.');
    }

    public static function selectListUnverified(): self
    {
        return new self('select_list_unverified', 'Eòlas will not send the first Riviera UAT getQuote until the Private Car panel is chosen. SelectList is optional in the Hosted eQuotes contract, and omitting it uses the first configured list. No request was sent.');
    }

    public static function selectListInvalid(): self
    {
        return new self('select_list_unverified', 'SelectList must be a whole number greater than zero. A scheme code was not used.');
    }

    public static function schemesRequestUnverified(): self
    {
        return new self(
            'request_unverified',
            'Guide v29 section 6.7 documents getSchemes. It has not been authorised, so no request was sent.',
        );
    }

    public static function soap(SoapFault $fault): self
    {
        $detail = trim($fault->faultcode.' '.$fault->faultstring);
        $lower = strtolower($detail);
        $connectivity = str_contains($lower, 'connect')
            || str_contains($lower, 'timed out')
            || str_contains($lower, 'timeout')
            || str_contains($lower, 'could not resolve');

        return new self(
            $connectivity ? 'connectivity' : 'soap_fault',
            $connectivity
                ? 'The Hosted eQuotes service could not be reached.'
                : 'The Hosted eQuotes service returned a SOAP fault.',
            null,
            true,
            self::redact($detail),
        );
    }

    public static function invalidXml(): self
    {
        return new self('invalid_xml', 'The Hosted eQuotes response could not be read as XML.');
    }

    public static function provider(string $code, string $message): self
    {
        $classification = $code === '3009' ? 'not_activated' : 'provider_error';
        $safe = $code === '3009'
            ? 'This Open GI product is not activated for the configured broker arrangement.'
            : 'Open GI returned an error. The quotation was not changed.';

        return new self($classification, $safe, $code, false, self::redact($message));
    }

    public static function redact(string $value): string
    {
        foreach (config('integrations.providers.hosted_quotes.brands', []) as $brand) {
            if (! is_array($brand)) {
                continue;
            }

            foreach (['requestor_id', 'broker_reference'] as $key) {
                $secret = trim((string) ($brand[$key] ?? ''));
                if ($secret !== '') {
                    $value = str_replace($secret, '[withheld]', $value);
                }
            }
        }

        return $value;
    }
}
