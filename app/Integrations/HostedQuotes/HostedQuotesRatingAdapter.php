<?php

namespace App\Integrations\HostedQuotes;

use App\Models\Brand;

/**
 * Home rating stays closed until the Home risk schema and product activation are confirmed.
 * This adapter does not build riskXML and does not call HostedQuotes.
 */
class HostedQuotesRatingAdapter
{
    public function __construct(private HostedQuotesSettings $settings) {}

    /**
     * @return array{called: bool, authorised: bool, blockers: list<string>}
     */
    /**
     * Motor enumeration access is not quotation authorisation.
     *
     * @return array{called: bool, authorised: bool, blockers: list<string>}
     */
    public function motor(Brand $brand): array
    {
        $live = $this->settings->environment() === 'live' && $this->settings->addressesMatch();
        $blockers = [
            'Private Car is prepared for Open GI Hosted eQuotes Motor. Taxi product TX is not used.',
            $live
                ? 'Live Open GI is the rating service for this broker. An authorised Get Quote sends the saved quotation. Saving and the XML preview do not.'
                : 'Production Motor rating stays closed. Diagnostic UAT rating is separate, limited to an authorised administrator in development, and a blank SelectList is omitted.',
        ];

        if ($this->settings->requestorId($brand) === '') {
            $blockers[] = 'No RequestorID is configured for this broker.';
        }

        if ($this->settings->brokerReference($brand) === '') {
            $blockers[] = 'No BrokerReference is configured for this broker.';
        }

        if ($this->settings->accountKey($brand) !== null && $this->settings->privateCarSelectList() === '') {
            $blockers[] = 'No Private Car SelectList is configured. A diagnostic request omits it, and Open GI uses the broker\'s first list. Production rating does not use that list.';
        }

        $blockers[] = $live
            ? 'Riviera and All Sport share this Live Hosted eQuotes account. A returned premium is an Open GI quotation. It is not a bound policy.'
            : 'A shared Hosted eQuotes account does not record which trading brand Open GI would use. A result from that account is a technical UAT result, not an All Sport policy quotation.';

        return [
            'called' => false,
            'authorised' => false,
            'blockers' => $blockers,
        ];
    }

    public function home(Brand $brand): array
    {
        return [
            'called' => false,
            'authorised' => false,
            'blockers' => $this->blockers($brand),
        ];
    }

    /**
     * @return list<string>
     */
    public function blockers(Brand $brand): array
    {
        $blockers = [
            'HostedQuoteRiskHome.xsd was not found. Home risk XML is not generated.',
            'HostedQuoteRiskMotor.xsd is a Motor schema and is not used for Home.',
            'Home getListNames for the tested arrangement returned Open GI error 3009: the aggregator, broker and product combination is not activated.',
            'Home quotation submission is switched off. No HostedQuotes request is sent.',
        ];

        if ($this->settings->brokerReference($brand) === '') {
            $blockers[] = 'No BrokerReference is configured for this broker.';
        }

        if ($this->settings->requestorId($brand) === '') {
            $blockers[] = 'No RequestorID is configured for this broker.';
        }

        return $blockers;
    }
}
