<?php

namespace App\Integrations\HostedQuotes;

use App\Models\Brand;
use App\Services\Motor\OpenGiVehicleCatalogue;

class HostedQuotesClient
{
    /** @var list<string> */
    private const READ_ONLY = ['getListNames', 'getList', 'getSchemes', 'getVehicleModels', 'getVehicleSpecs'];

    public function __construct(
        private HostedQuotesTransport $transport,
        private HostedQuotesRequestXml $xml,
        private HostedQuotesSettings $settings,
        private HostedQuotesAudit $audit,
        private HostedQuotesSingleUsePermit $permit,
        private HostedQuotesMotorQuotePermit $quotePermit,
        private HostedQuotesExchange $exchange,
        private HostedQuotesQuoteResponse $responses,
        private HostedQuotesVehicleResponse $vehicles,
    ) {}

    public function getListNames(Brand $brand, string $product): string
    {
        $requestorId = $this->requestor($brand);

        return $this->read('getListNames', $brand, $product, [
            'requestXML' => $this->xml->listNames($requestorId, $product, $this->settings->country()),
        ]);
    }

    public function getListByName(Brand $brand, string $product, string $listName): string
    {
        $requestorId = $this->requestor($brand);

        return $this->read('getList', $brand, $product, [
            'requestXML' => $this->xml->listByName($requestorId, $product, $listName),
        ]);
    }

    public function getListByField(Brand $brand, string $product, string $fieldPath): string
    {
        $reference = $this->permit->brokerReferenceOverride() ?? $this->settings->brokerReference($brand);

        if ($reference === '') {
            throw HostedQuotesException::brokerReferenceMissing();
        }

        if (! $this->permit->allowsField($brand, $product, $fieldPath) && ! $this->settings->lookupsAuthorised()) {
            $this->audit->record($brand, 'getList', 'not_authorised', $product, 'This field lookup is not covered by the armed single-use permit. No request was sent.');

            throw HostedQuotesException::notAuthorised();
        }

        $requestorId = $this->requestor($brand);

        return $this->read('getList', $brand, $product, [
            'requestXML' => $this->xml->listByField($requestorId, $product, $fieldPath, $reference),
        ]);
    }

    public function getSchemes(Brand $brand, string $product): string
    {
        if (! $this->permit->allowsSchemes($brand, $product)) {
            $this->audit->record($brand, 'getSchemes', 'request_unverified', $product, 'getSchemes is documented and has not been authorised.');

            throw HostedQuotesException::schemesRequestUnverified();
        }

        return $this->read('getSchemes', $brand, $product, [
            'requestXML' => $this->xml->schemes($this->requestor($brand)),
        ]);
    }

    /**
     * One UAT getVehicleModels call. The single-use permit must already name the make.
     *
     * @return array{xml: string, parsed: array<string, mixed>, http_status: ?string}
     */
    public function getVehicleModels(Brand $brand, string $make): array
    {
        return $this->vehicleCall('getVehicleModels', $brand, $this->xml->vehicleModels($this->requestor($brand), $make));
    }

    /**
     * One UAT getVehicleSpecs call. The model must already have been returned by getVehicleModels.
     *
     * @return array{xml: string, parsed: array<string, mixed>, http_status: ?string}
     */
    public function getVehicleSpecs(Brand $brand, string $make, string $model): array
    {
        return $this->vehicleCall('getVehicleSpecs', $brand, $this->xml->vehicleSpecs($this->requestor($brand), $make, $model));
    }

    public function getQuote(Brand $brand, string $product): string
    {
        $this->audit->record($brand, 'getQuote', 'quote_not_authorised', $product, 'Home quotation is not authorised.');

        throw HostedQuotesException::quoteNotAuthorised();
    }

    /**
     * One Riviera UAT Motor getQuote. The permit must already be granted.
     * A response without a usable premium is not treated as a price.
     *
     * @return array{xml: string, parsed: array<string, mixed>, http_status: ?string}
     */
    public function getMotorQuote(Brand $brand, string $requestXml, string $riskXml): array
    {
        $liveEndpoint = 'https://openquote.co.uk/OpenQuote/HostedQuotes';

        $live = $this->settings->environment() === 'live' || $this->settings->endpoint() === $liveEndpoint;

        if (! $this->quotePermit->allows($brand, 'Motor', $requestXml, $riskXml)) {
            if ($live && ! $this->settings->liveQuoteSubmissionAuthorised()) {
                $this->audit->record(
                    $brand,
                    'getQuote',
                    'live_not_authorised',
                    'Motor',
                    'Live Open GI is configured. A Live getQuote has not been authorised. No request was sent.',
                    null,
                    null,
                    null,
                    null,
                    null,
                    $this->ratingContext($brand),
                );

                throw new HostedQuotesException('live_not_authorised', 'Live Open GI is configured. A Live getQuote has not been authorised. No request was sent.');
            }
        }

        if (! $this->quotePermit->allows($brand, 'Motor', $requestXml, $riskXml)) {
            $this->audit->record(
                $brand,
                'getQuote',
                'quote_not_authorised',
                'Motor',
                'Motor getQuote is not authorised. No request was sent.',
                null,
                null,
                null,
                null,
                null,
                $this->ratingContext($brand),
            );

            throw new HostedQuotesException('quote_not_authorised', 'Motor getQuote is not authorised. No request was sent.');
        }

        $this->quotePermit->consume();
        $started = hrtime(true);
        $this->exchange->quote($requestXml, $riskXml);

        try {
            $xml = $this->transport->call('getQuote', [
                'requestXML' => $requestXml,
                'riskXML' => $riskXml,
            ]);
            $this->exchange->response($xml);
            $parsed = $this->responses->parse($xml);
        } catch (HostedQuotesException $exception) {
            $this->audit->record(
                $brand,
                'getQuote',
                $exception->classification,
                'Motor',
                $exception->getMessage(),
                (int) ((hrtime(true) - $started) / 1_000_000),
                $exception->providerCode,
                $exception->providerMessage,
                null,
                $this->exchange->httpStatus,
                $this->ratingContext($brand),
            );

            throw $exception;
        }

        $providerError = $parsed['result'] === 'provider_validation';
        $this->audit->record(
            $brand,
            'getQuote',
            $providerError ? 'provider_error' : 'ok',
            'Motor',
            $providerError ? 'Open GI returned a validation error. No premium was stored.' : null,
            (int) ((hrtime(true) - $started) / 1_000_000),
            $parsed['provider_code'],
            $parsed['provider_message'],
            $xml,
            $this->exchange->httpStatus,
            $this->ratingContext($brand),
        );

        return [
            'xml' => $xml,
            'parsed' => $parsed,
            'http_status' => $this->exchange->httpStatus,
        ];
    }

    /**
     * @return array{rating_environment: string, endpoint_host: string, branch: string, branch_transmitted: bool}
     */
    private function ratingContext(Brand $brand): array
    {
        $host = parse_url($this->settings->endpoint(), PHP_URL_HOST);

        return [
            'rating_environment' => $this->settings->environment(),
            'endpoint_host' => is_string($host) ? $host : '',
            'branch' => $this->settings->branch($brand),
            'branch_transmitted' => false,
        ];
    }

    /**
     * @param  array<string, string>  $parameters
     */
    private function read(string $operation, Brand $brand, string $product, array $parameters): string
    {
        if (! in_array($operation, self::READ_ONLY, true)) {
            throw HostedQuotesException::quoteNotAuthorised();
        }

        $requestXml = $parameters['requestXML'] ?? '';
        $attempts = max(1, (int) config('integrations.providers.hosted_quotes.retry_times', 2));

        if ($this->permit->armed()) {
            if (! $this->permit->allowsCall($brand, $operation, $product, $requestXml)) {
                $this->audit->record($brand, $operation, 'not_authorised', $product, 'This call is outside the armed single-use lookup. No request was sent.');

                throw HostedQuotesException::notAuthorised();
            }

            $this->permit->consume();
            $attempts = 1;
        } elseif (! $this->settings->externalCallsAuthorised() && ! $this->settings->lookupsAuthorised()) {
            $this->audit->record($brand, $operation, 'not_authorised', $product, 'External Open GI calls are not authorised.');

            throw HostedQuotesException::notAuthorised();
        }
        $started = hrtime(true);
        $last = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $xml = $this->transport->call($operation, $parameters);

                if (! in_array($operation, ['getVehicleModels', 'getVehicleSpecs'], true)) {
                    $this->audit->record(
                        $brand,
                        $operation,
                        'ok',
                        $product,
                        null,
                        (int) ((hrtime(true) - $started) / 1_000_000),
                    );
                }

                return $xml;
            } catch (HostedQuotesException $exception) {
                $last = $exception;
                if (! $exception->retryable || $attempt === $attempts) {
                    $this->audit->record(
                        $brand,
                        $operation,
                        $exception->classification,
                        $product,
                        $exception->getMessage(),
                        (int) ((hrtime(true) - $started) / 1_000_000),
                        $exception->providerCode,
                        $exception->providerMessage,
                    );

                    throw $exception;
                }
            }
        }

        throw $last ?? HostedQuotesException::notAuthorised();
    }

    /**
     * @return array{xml: string, parsed: array<string, mixed>, http_status: ?string}
     */
    private function vehicleCall(string $operation, Brand $brand, string $requestXml): array
    {
        $started = hrtime(true);
        $xml = $this->read($operation, $brand, 'Motor', ['requestXML' => $requestXml]);
        $parsed = $this->vehicles->parse($xml);
        $providerError = $parsed['result'] === 'provider_validation';
        $this->audit->record(
            $brand,
            $operation,
            $providerError ? 'provider_error' : 'ok',
            'Motor',
            $providerError ? 'Open GI returned a validation error. No vehicle catalogue was stored.' : null,
            (int) ((hrtime(true) - $started) / 1_000_000),
            $parsed['provider_code'],
            $parsed['provider_message'],
            $xml,
            $this->exchange->httpStatus,
        );

        if ($operation === 'getVehicleSpecs' && ! $providerError) {
            app(OpenGiVehicleCatalogue::class)->forget();
        }

        return [
            'xml' => $xml,
            'parsed' => $parsed,
            'http_status' => $this->exchange->httpStatus,
        ];
    }

    private function requestor(Brand $brand): string
    {
        $requestorId = $this->settings->requestorId($brand);

        if ($requestorId === '') {
            throw HostedQuotesException::requestorMissing();
        }

        return $requestorId;
    }
}
