<?php

namespace App\Integrations\HostedQuotes;

use DOMDocument;
use DOMElement;

/**
 * Builds the inner request documents from the Hosted eQuotes guide v28 samples
 * and the confirmed Motor getListNames call. The result is a string for the
 * SOAP requestXML parameter. It is not inserted as child nodes.
 */
class HostedQuotesRequestXml
{
    public function listNames(string $requestorId, string $product, string $country): string
    {
        return $this->document([
            'RequestorID' => $requestorId,
            'Product' => $product,
            'Country' => $country,
        ]);
    }

    /**
     * Guide sample: RequestorID, Product, ListName. BrokerReference is not in that sample.
     */
    public function listByName(string $requestorId, string $product, string $listName): string
    {
        return $this->document([
            'RequestorID' => $requestorId,
            'Product' => $product,
            'ListName' => $listName,
        ]);
    }

    /**
     * Guide sample for a field path. BrokerReference is included only when one is configured.
     */
    public function listByField(string $requestorId, string $product, string $fieldPath, ?string $brokerReference): string
    {
        if ($brokerReference === null || trim($brokerReference) === '') {
            throw HostedQuotesException::brokerReferenceMissing();
        }

        return $this->document([
            'RequestorID' => $requestorId,
            'Product' => $product,
            'Field' => $fieldPath,
            'StyleID' => '0',
            'BrokerReference' => $brokerReference,
        ]);
    }

    /**
     * Guide v29 section 6.7. RequestorID, Product and Country. This does not return a BrokerReference.
     */
    /**
     * Historical Hosted eQuotes sample. Product, RequestorID, Make and Country.
     * Make is the verified Open GI make code. A registration is not part of this request.
     */
    public function vehicleModels(string $requestorId, string $make): string
    {
        return $this->vehicleRequest($requestorId, $make, null);
    }

    /**
     * Historical Hosted eQuotes sample. Product, RequestorID, Make, Model and Country.
     * The model must be a value returned by getVehicleModels. It is not inferred from a registration.
     */
    public function vehicleSpecs(string $requestorId, string $make, string $model): string
    {
        return $this->vehicleRequest($requestorId, $make, $model);
    }

    public function schemes(string $requestorId): string
    {
        if (trim($requestorId) === '') {
            throw HostedQuotesException::requestorMissing();
        }

        return $this->document([
            'RequestorID' => trim($requestorId),
            'Product' => 'Motor',
            'Country' => 'UK',
        ]);
    }

    /**
     * The same getSchemes document with the RequestorID replaced. It is not sent.
     */
    public function redactedSchemes(bool $requestorConfigured): string
    {
        return $this->document([
            'RequestorID' => $requestorConfigured ? '[configured]' : '[not configured]',
            'Product' => 'Motor',
            'Country' => 'UK',
        ]);
    }

    /**
     * Guide v29 section 5.1. Product, RequestorID and BrokerReference are required.
     * Quote Id is required by the sample and is supplied by the caller. This method does not invent one.
     * SelectList is written only when the caller supplies a whole number greater than zero.
     */
    public function motorQuote(string $requestorId, string $brokerReference, string $quoteId, ?string $selectList = null): string
    {
        if (trim($requestorId) === '') {
            throw HostedQuotesException::requestorMissing();
        }

        if (trim($brokerReference) === '') {
            throw HostedQuotesException::brokerReferenceMissing();
        }

        if (trim($quoteId) === '') {
            throw HostedQuotesException::quoteIdUnverified();
        }

        $list = $this->selectList($selectList);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $request = $dom->createElement('Request');
        $dom->appendChild($request);
        $this->child($request, 'Product', 'Motor');
        $this->child($request, 'RequestorID', trim($requestorId));
        $quote = $dom->createElement('Quote');
        $quote->setAttribute('Id', trim($quoteId));
        $request->appendChild($quote);
        $this->child($quote, 'BrokerReference', trim($brokerReference));

        if ($list !== null) {
            $this->child($quote, 'SelectList', $list);
        }

        $xml = $dom->saveXML($request);

        return is_string($xml) ? $xml : '';
    }

    /**
     * Redacted section 5.1 shape. BrokerReference is included only when one is configured,
     * and neither secret is placed in the preview.
     */
    public function redactedMotorQuote(string $quoteId, bool $requestorConfigured, bool $brokerConfigured, ?string $selectList = null): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $request = $dom->createElement('Request');
        $dom->appendChild($request);
        $this->child($request, 'Product', 'Motor');
        $this->child($request, 'RequestorID', $requestorConfigured ? '[configured]' : '[not configured]');
        $quote = $dom->createElement('Quote');
        $quote->setAttribute('Id', trim($quoteId) !== '' ? trim($quoteId) : '[quotation reference]');
        $request->appendChild($quote);

        if ($brokerConfigured) {
            $this->child($quote, 'BrokerReference', '[configured]');
        }

        $list = $this->selectList($selectList);

        if ($list !== null) {
            $this->child($quote, 'SelectList', $list);
        }

        $xml = $dom->saveXML($request);

        return is_string($xml) ? $xml : '';
    }

    private function vehicleRequest(string $requestorId, string $make, ?string $model): string
    {
        if (trim($requestorId) === '') {
            throw HostedQuotesException::requestorMissing();
        }

        if (trim($make) === '') {
            throw new HostedQuotesException('not_authorised', 'The Open GI make code is missing. No vehicle request was sent.');
        }

        if ($model !== null && trim($model) === '') {
            throw new HostedQuotesException('not_authorised', 'The Open GI model is missing. No vehicle specification request was sent.');
        }

        $children = [
            'Product' => 'Motor',
            'RequestorID' => trim($requestorId),
            'Make' => trim($make),
        ];

        if ($model !== null) {
            $children['Model'] = trim($model);
        }

        $children['Country'] = 'UK';

        return $this->document($children);
    }

    private function selectList(?string $selectList): ?string
    {
        if ($selectList === null || trim($selectList) === '') {
            return null;
        }

        $list = trim($selectList);

        if (preg_match('/^[1-9]\d*$/', $list) !== 1) {
            throw HostedQuotesException::selectListInvalid();
        }

        return $list;
    }

    private function child(DOMElement $parent, string $name, string $value): void
    {
        $element = $parent->ownerDocument?->createElement($name);

        if (! $element instanceof DOMElement || $parent->ownerDocument === null) {
            return;
        }

        $element->appendChild($parent->ownerDocument->createTextNode($value));
        $parent->appendChild($element);
    }

    /**
     * @param  array<string, string>  $children
     */
    private function document(array $children): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = false;
        $request = $dom->createElement('Request');
        $dom->appendChild($request);

        foreach ($children as $name => $value) {
            $element = $dom->createElement($name);
            $element->appendChild($dom->createTextNode($value));
            $request->appendChild($element);
        }

        $xml = $dom->saveXML($request);

        return is_string($xml) ? $xml : '';
    }
}
