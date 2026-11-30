<?php

namespace App\Integrations\OpenGi;

use DOMDocument;
use DOMElement;
use SoapClient;
use SoapFault;
use Throwable;

/**
 * Calls the configured OpenInterchange WSDL. TLS verification stays on.
 * The service address comes from the WSDL. A different endpoint is not substituted.
 */
class OpenGiInterchangeSoapClient implements OpenGiInterchangeTransport
{
    public function processMessage(string $envelope): string
    {
        if (app()->runningUnitTests()) {
            throw new OpenGiInterchangeException('Open GI transmission is not available while tests are running.');
        }

        if (! class_exists(SoapClient::class)) {
            throw new OpenGiInterchangeException('PHP SOAP support is not installed.');
        }

        $config = config('integrations.providers.open_gi_interchange');

        if (($config['enabled'] ?? false) !== true || ($config['transmit'] ?? false) !== true) {
            throw new OpenGiInterchangeException('Open GI transmission is not authorised.');
        }

        if ((string) ($config['branch'] ?? '') !== '1') {
            throw new OpenGiInterchangeException('Transmission is limited to Open GI test branch 1.');
        }

        $wsdl = is_string($config['wsdl'] ?? null) ? $config['wsdl'] : '';

        if (! str_starts_with($wsdl, 'https://')) {
            throw new OpenGiInterchangeException('The OpenInterchange WSDL is not an HTTPS address.');
        }

        $timeout = max(1, (int) ($config['timeout_seconds'] ?? 45));

        try {
            $location = $this->serviceAddress($wsdl);

            if (! str_starts_with($location, 'https://')) {
                throw new OpenGiInterchangeException('The OpenInterchange service address is not an approved HTTPS endpoint.');
            }

            $client = new SoapClient($wsdl, [
                'trace' => true,
                'exceptions' => true,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'connection_timeout' => $timeout,
                'location' => $location,
                'stream_context' => stream_context_create([
                    'ssl' => [
                        'verify_peer' => true,
                        'verify_peer_name' => true,
                    ],
                    'http' => [
                        'timeout' => $timeout,
                    ],
                ]),
            ]);
            $parameters = $this->parameters($envelope);
            $parameters['timeout'] = (int) ($parameters['timeout'] ?? $timeout);
            $client->__soapCall('processMessage', [$parameters]);
        } catch (OpenGiInterchangeException $exception) {
            throw $exception;
        } catch (SoapFault $exception) {
            $response = isset($client) ? (string) $client->__getLastResponse() : '';

            if ($response !== '' && ! str_contains($response, 'Fault')) {
                return $response;
            }

            throw new OpenGiInterchangeException($this->safeFault($exception));
        } catch (Throwable $exception) {
            if ($this->timedOut($exception)) {
                throw new OpenGiInterchangeTimeout('The Open GI request did not finish.', 0, $exception);
            }

            throw new OpenGiInterchangeException('The OpenInterchange WSDL could not be used. '.$this->safeText($exception->getMessage()));
        }

        $response = (string) $client->__getLastResponse();

        if ($response === '') {
            throw new OpenGiInterchangeException('Open GI returned an empty response.');
        }

        return $response;
    }

    private function serviceAddress(string $wsdl): string
    {
        $contents = @file_get_contents($wsdl, false, stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
            'http' => [
                'timeout' => 20,
            ],
        ]));

        if (! is_string($contents) || $contents === '') {
            $error = error_get_last();

            throw new OpenGiInterchangeException('The OpenInterchange WSDL could not be read.'.(is_array($error) ? ' '.$this->safeText((string) ($error['message'] ?? '')) : ''));
        }

        $dom = new DOMDocument;

        if (@$dom->loadXML($contents) !== true) {
            throw new OpenGiInterchangeException('The OpenInterchange WSDL could not be read.');
        }

        $address = $dom->getElementsByTagName('address')->item(0);

        return $address instanceof DOMElement ? $address->getAttribute('location') : '';
    }

    /**
     * @return array<string, string>
     */
    private function parameters(string $envelope): array
    {
        $dom = new DOMDocument;

        if (@$dom->loadXML($envelope) !== true) {
            throw new OpenGiInterchangeException('The OpenInterchange request could not be read.');
        }

        $process = $dom->getElementsByTagName('processMessage')->item(0);

        if (! $process instanceof DOMElement) {
            throw new OpenGiInterchangeException('The OpenInterchange request has no processMessage operation.');
        }

        $parameters = [];

        foreach ($process->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            if ($child->localName === 'xmlSubmission') {
                $inner = '';

                foreach ($child->childNodes as $nested) {
                    $inner .= $dom->saveXML($nested);
                }

                $parameters['xmlSubmission'] = trim($inner);

                continue;
            }

            $parameters[$child->localName] = trim($child->textContent);
        }

        return $parameters;
    }

    private function safeFault(SoapFault $exception): string
    {
        $code = trim((string) $exception->faultcode);
        $text = $this->safeText((string) $exception->faultstring);

        return trim('Open GI returned a SOAP fault'.($code !== '' ? ' '.$code : '').($text !== '' ? ': '.$text : '.'));
    }

    private function safeText(string $text): string
    {
        $text = (string) preg_replace('/(licenceKey|marsReference|bNumber)[^<\\s]*/i', '$1', $text);

        return trim((string) preg_replace('/\\s+/', ' ', $text));
    }

    private function timedOut(Throwable $exception): bool
    {
        $text = strtolower($exception->getMessage());

        return str_contains($text, 'timed out') || str_contains($text, 'timeout');
    }
}
