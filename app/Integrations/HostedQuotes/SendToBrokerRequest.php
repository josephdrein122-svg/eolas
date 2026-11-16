<?php

namespace App\Integrations\HostedQuotes;

use DOMDocument;
use DOMElement;

/**
 * Builds the inner sendToBroker request from Guide v29 section 5.2.
 * It does not call SOAP and it does not use create-brooms.
 */
class SendToBrokerRequest
{
    /**
     * @return array{xml: ?string, sent: false, reason: string}
     */
    public function build(string $requestorId, string $quoteReference, string $sequence, ?string $method): array
    {
        if (! in_array($method, ['instream', 'xstream'], true)) {
            return [
                'xml' => null,
                'sent' => false,
                'reason' => 'The InStream or xStream choice is not recorded for this broker. No transfer request was built.',
            ];
        }

        if (trim($requestorId) === '' || trim($quoteReference) === '' || trim($sequence) === '') {
            return [
                'xml' => null,
                'sent' => false,
                'reason' => 'sendToBroker needs the RequestorID and the quote reference and sequence returned by getQuote. None was invented.',
            ];
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $request = $dom->createElement('Request');
        $dom->appendChild($request);
        $this->text($request, 'RequestorID', trim($requestorId));
        $quote = $dom->createElement('Quote');
        $quote->setAttribute('ref', trim($quoteReference));
        $quote->setAttribute('seq', trim($sequence));
        $request->appendChild($quote);
        $risk = $dom->createElement('Risk');
        $request->appendChild($risk);

        if ($method === 'xstream') {
            $this->xstream($risk);
        } else {
            $this->instream($risk);
        }

        $xml = $dom->saveXML($request);

        return [
            'xml' => is_string($xml) ? $xml : null,
            'sent' => false,
            'reason' => 'The inner request is built from Guide v29. It has not been sent.',
        ];
    }

    private function instream(DOMElement $risk): void
    {
        $data = $this->element($risk, 'APMDATA');
        $policy = $this->element($data, 'APMPOL');
        $this->text($this->element($policy, 'P.PY'), 'Exec', 'WEB');
        $client = $this->element($data, 'APMCLIENT');
        $this->text($this->element($client, 'P.CM'), 'Exec', 'WEB');
    }

    private function xstream(DOMElement $risk): void
    {
        $stream = $this->element($risk, 'XSTREAMDATA');
        $this->text($this->element($stream, 'job'), 'queue', '1');
        $parameters = $this->element($this->element($stream, 'parameters'), 'yzt');
        $this->text($parameters, 'char20.1', 'create-apm');
        $data = $this->element($risk, 'APMDATA');
        $policy = $this->element($data, 'apmpolicy');
        $this->text($this->element($policy, 'p.py'), 'exec', 'WEB');
        $prospect = $this->element($data, 'prospect');
        $this->text($this->element($prospect, 'p.cm'), 'exec', 'WEB');
    }

    private function element(DOMElement $parent, string $name): DOMElement
    {
        $element = $parent->ownerDocument?->createElement($name);

        if (! $element instanceof DOMElement) {
            throw HostedQuotesException::invalidXml();
        }

        $parent->appendChild($element);

        return $element;
    }

    private function text(DOMElement $parent, string $name, string $value): void
    {
        $element = $this->element($parent, $name);
        $element->appendChild($element->ownerDocument->createTextNode($value));
    }
}
