<?php

namespace App\Integrations\HostedQuotes;

use App\Models\Brand;

/**
 * One in-memory UAT Motor getQuote for Riviera. Granting it does not send the request.
 * The broad external-call switches stay off.
 */
class HostedQuotesMotorQuotePermit
{
    private bool $armed = false;

    private bool $consumed = false;

    private ?string $selectList = null;

    private string $mode = 'panel';

    public function grant(HostedQuotesSettings $settings): void
    {
        $selectList = $settings->privateCarSelectList();

        if ($selectList === '') {
            throw HostedQuotesException::selectListUnverified();
        }

        if (! $settings->addressesMatch()) {
            throw new HostedQuotesException('not_authorised', 'The single-use Motor quotation needs the WSDL and endpoint on the same Hosted eQuotes environment. No request was sent.');
        }

        if ($settings->externalCallsAuthorised() || $settings->enumerationRetrievalAuthorised()) {
            throw new HostedQuotesException('not_authorised', 'The broad Hosted eQuotes switches are on. The single-use Motor quotation was not granted.');
        }

        if ($this->armed) {
            throw new HostedQuotesException('not_authorised', 'A single-use Motor quotation is already armed. No further request was sent.');
        }

        $this->consumed = false;
        $this->selectList = $selectList;
        $this->mode = 'panel';
        $this->armed = true;
    }

    /**
     * One diagnostic getQuote that omits SelectList. It does not replace the panel grant
     * and it is not available to a production quotation.
     */
    public function grantDefaultPanel(HostedQuotesSettings $settings): void
    {
        if (! $settings->addressesMatch()) {
            throw new HostedQuotesException('not_authorised', 'The default-panel test needs the WSDL and endpoint on the same Hosted eQuotes environment. No request was sent.');
        }

        if ($settings->externalCallsAuthorised() || $settings->enumerationRetrievalAuthorised()) {
            throw new HostedQuotesException('not_authorised', 'The broad Hosted eQuotes switches are on. The default-panel test was not granted.');
        }

        if ($this->armed) {
            throw new HostedQuotesException('not_authorised', 'A single-use Motor quotation is already armed. No further request was sent.');
        }

        $selectList = $settings->privateCarSelectList();
        $this->consumed = false;
        $this->selectList = $selectList !== '' ? $selectList : null;
        $this->mode = 'default_panel';
        $this->armed = true;
    }

    public function armed(): bool
    {
        return $this->armed && ! $this->consumed;
    }

    public function consumed(): bool
    {
        return $this->consumed;
    }

    public function allows(Brand $brand, string $product, string $requestXml, string $riskXml): bool
    {
        if (! $this->armed()) {
            return false;
        }

        $sharedShape = $product === 'Motor'
            && str_contains($requestXml, '<Product>Motor</Product>')
            && str_contains($requestXml, '<BrokerReference>')
            && str_contains($requestXml, '<Quote ')
            && str_starts_with(ltrim($riskXml), '<Risk')
            && ! str_contains($requestXml, '<ListName>')
            && ! str_contains($requestXml, 'sendToBroker')
            && ! str_contains($requestXml, '<Brand');

        if ($this->mode === 'default_panel') {
            $account = config('integrations.providers.hosted_quotes.brands.'.$brand->code.'.account');
            $panel = $this->selectList === null
                ? ! str_contains($requestXml, '<SelectList')
                : str_contains($requestXml, '<SelectList>'.$this->selectList.'</SelectList>')
                    && substr_count($requestXml, '<SelectList>') === 1;

            return $account === 'riviera_group'
                && $sharedShape
                && $panel;
        }

        return $this->selectList !== null
            && $brand->code === 'RIV'
            && $sharedShape
            && str_contains($requestXml, '<SelectList>'.$this->selectList.'</SelectList>')
            && substr_count($requestXml, '<SelectList>') === 1;
    }

    public function consume(): void
    {
        $this->armed = false;
        $this->selectList = null;
        $this->mode = 'panel';
        $this->consumed = true;
    }
}
