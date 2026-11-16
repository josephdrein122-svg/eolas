<?php

namespace App\Integrations\HostedQuotes;

use DOMDocument;
use DOMElement;

/**
 * Reads the getQuote response shown in Guide v29 section 5.1.
 * A missing premium is not replaced with a calculated price.
 */
class HostedQuotesQuoteResponse
{
    /**
     * @var list<string>
     */
    private const MODELLED_FIELDS = [
        'Premium',
        'VolXS',
        'TotalXS',
        'IPT',
        'InsurerName',
        'SchemeReference',
        'SchemeID',
        'GuaranteeFlag',
        'eSuccess',
        'ReferOrRefuse',
        'ReferOrRefuseReason',
    ];

    /**
     * @return array{charge_basis: ?string, request_id: ?string, broker_reference: ?string, quote_reference: ?string, result: string, provider_code: ?string, provider_message: ?string, outcomes: list<array<string, mixed>>}
     */
    public function parse(string $xml): array
    {
        $document = $this->document($xml);
        $request = $document->getElementsByTagName('QuoteRequest')->item(0);
        $quotes = $document->getElementsByTagName('Quotes')->item(0);
        $error = $this->providerError($document);
        $outcomes = [];

        foreach ($document->getElementsByTagName('Quote') as $quote) {
            if (! $quote instanceof DOMElement || $quote->parentNode?->nodeName !== 'Quotes') {
                continue;
            }

            $premium = $this->text($quote, 'Premium');
            $decision = $this->text($quote, 'ReferOrRefuse');
            $displayPremium = $this->displayPremium($premium, $decision);
            $classification = $this->classification($displayPremium, $decision, $premium);
            $outcomes[] = [
                'sequence' => $quote->getAttribute('seq') ?: null,
                'premium' => $premium,
                'display_premium' => $displayPremium,
                'voluntary_excess' => $this->text($quote, 'VolXS'),
                'total_excess' => $this->text($quote, 'TotalXS'),
                'ipt' => $this->text($quote, 'IPT') ?? $this->text($quote, 'IPTAmount'),
                'pre_ipt_premium' => $this->text($quote, 'PreIPTPremium'),
                'insurer' => $this->text($quote, 'InsurerName'),
                'scheme_reference' => $this->text($quote, 'SchemeReference'),
                'scheme_id' => $this->text($quote, 'SchemeID'),
                'guarantee_flag' => $this->text($quote, 'GuaranteeFlag'),
                'provider_marker' => $this->text($quote, 'eSuccess'),
                'decision' => $decision,
                'decision_reason' => $this->text($quote, 'ReferOrRefuseReason'),
                'workings' => $this->workingsText($quote),
                'provider_fields' => $this->providerFields($quote),
                'outcome' => $displayPremium !== null ? 'quoted' : ($decision !== null ? strtolower($decision) : 'not_recorded'),
                'classification' => $classification,
            ];
        }

        return [
            'charge_basis' => $request instanceof DOMElement ? ($request->getAttribute('ChargeBasis') ?: null) : null,
            'request_id' => $request instanceof DOMElement ? ($request->getAttribute('Id') ?: null) : null,
            'broker_reference' => $request instanceof DOMElement ? ($request->getAttribute('brokerRef') ?: null) : null,
            'quote_reference' => $quotes instanceof DOMElement ? ($quotes->getAttribute('ref') ?: null) : null,
            'result' => $this->result($outcomes, $error),
            'provider_code' => $error['code'] ?? null,
            'provider_message' => $error['message'] ?? null,
            'outcomes' => $outcomes,
        ];
    }

    private function document(string $xml): DOMDocument
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded !== true) {
            throw HostedQuotesException::invalidXml();
        }

        return $document;
    }

    private function text(DOMElement $parent, string $name): ?string
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->nodeName === $name) {
                $value = trim($child->textContent);

                return $value === '' ? null : $value;
            }
        }

        return null;
    }

    /**
     * Insurer calculation text, including a CDLERR explanation, is separate from ReferOrRefuseReason.
     */
    private function workingsText(DOMElement $quote): ?string
    {
        $messages = [];

        foreach ($quote->getElementsByTagName('*') as $child) {
            if (! $child instanceof DOMElement || in_array($child->nodeName, self::MODELLED_FIELDS, true)) {
                continue;
            }

            $text = trim($child->textContent);

            if ($text === '' || $child->getElementsByTagName('*')->length > 0) {
                continue;
            }

            if (in_array($child->nodeName, ['Workings', 'CDLERR'], true) || str_contains($text, 'CDLERR')) {
                $messages[$text] = $text;
            }
        }

        return $messages === [] ? null : implode("\n", $messages);
    }

    /**
     * Guide v29 section 5.1.2 does not name every child a provider may return.
     * An unmodelled child, including a tax amount, stays with its own element name.
     *
     * @return list<array{name: string, value: ?string}>
     */
    private function providerFields(DOMElement $quote): array
    {
        $fields = [];

        foreach ($quote->childNodes as $child) {
            if (! $child instanceof DOMElement || in_array($child->nodeName, self::MODELLED_FIELDS, true)) {
                continue;
            }

            $value = trim($child->textContent);
            $fields[] = [
                'name' => $child->nodeName,
                'value' => $value === '' ? null : $value,
            ];
        }

        return $fields;
    }

    /**
     * A missing, refused, referred, or sentinel premium is not a price to display.
     * Guide v29 treats about £1 and £9999 as premiums that are not guaranteed.
     */
    private function displayPremium(?string $premium, ?string $decision): ?string
    {
        if ($premium === null || $decision !== null || ! is_numeric($premium)) {
            return null;
        }

        $amount = (float) $premium;

        if ($amount <= 0 || $amount === 1.0 || $amount === 9999.0) {
            return null;
        }

        return $premium;
    }

    /**
     * @return array{code: string, message: string}|null
     */
    private function providerError(DOMDocument $document): ?array
    {
        foreach ($document->getElementsByTagName('Error') as $error) {
            if (! $error instanceof DOMElement) {
                continue;
            }

            $message = $this->text($error, 'Message') ?? '';
            $details = $this->text($error, 'Details');

            if ($details !== null && $details !== $message) {
                $message = trim($message.' '.$details);
            }

            return [
                'code' => $this->text($error, 'Id') ?? '',
                'message' => $message,
            ];
        }

        return null;
    }

    private function classification(?string $displayPremium, ?string $decision, ?string $premium): string
    {
        if ($premium !== null && is_numeric($premium) && (float) $premium === 9999.0) {
            return 'manual_review';
        }

        if ($displayPremium !== null) {
            return 'quoted';
        }

        $decision = strtoupper(trim((string) $decision));

        if (str_starts_with($decision, 'REFER')) {
            return 'referral';
        }

        if (str_starts_with($decision, 'REFUSE')) {
            return 'refusal';
        }

        return 'no_price';
    }

    /**
     * @param  list<array<string, mixed>>  $outcomes
     * @param  array{code: string, message: string}|null  $error
     */
    private function result(array $outcomes, ?array $error): string
    {
        if ($error !== null) {
            return 'provider_validation';
        }

        $classifications = array_values(array_unique(array_column($outcomes, 'classification')));

        if ($classifications === []) {
            return 'no_price';
        }

        if (in_array('quoted', $classifications, true)) {
            return count($classifications) === 1 ? 'quoted' : 'mixed';
        }

        if ($classifications === ['referral']) {
            return 'referral';
        }

        if ($classifications === ['refusal']) {
            return 'refusal';
        }

        if (in_array('referral', $classifications, true) || in_array('refusal', $classifications, true)) {
            return 'mixed';
        }

        if ($classifications === ['manual_review']) {
            return 'manual_review';
        }

        return 'no_price';
    }
}
