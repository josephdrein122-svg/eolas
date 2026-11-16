<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Models\Brand;
use App\Models\Quotation;

/**
 * Prepares a Private Car quotation for Hosted eQuotes and stops before getQuote.
 */
class MotorQuotePreparation
{
    public function __construct(
        private MotorRiskXml $xml,
        private MotorEnumerationCatalogue $lists,
        private HostedQuotesEnumerationService $enumerations,
        private HostedQuotesSettings $settings,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function prepare(Quotation $quotation, bool $allowMissingAbi = false): array
    {
        abort_unless($quotation->product?->code === 'private_car', 404);
        $quotation->loadMissing(['customer', 'latestVersion', 'brand']);
        $proposal = $quotation->latestVersion?->proposal_data ?? [];
        $values = is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [];
        $selections = is_array($proposal['motor_risk']['selections'] ?? null) ? $proposal['motor_risk']['selections'] : [];
        $recordedBirth = $quotation->customer?->date_of_birth;

        if ((! is_string($values['date_of_birth'] ?? null) || $values['date_of_birth'] === '') && $recordedBirth instanceof \DateTimeInterface) {
            $values['date_of_birth'] = $recordedBirth->format('Y-m-d');
        }

        $confirmedVehicle = app(OpenGiVehicleSelection::class)->confirmedForRating($proposal, $values);

        if ($confirmedVehicle !== null) {
            $selections['vehicle_abi_code'] = [
                'provider_code' => true,
                'abi_code' => $confirmedVehicle['abi_code'],
                'identifier' => $confirmedVehicle['identifier'],
                'label' => $confirmedVehicle['description'],
            ];
        } else {
            unset($selections['vehicle_abi_code']);
        }

        $drivers = is_array($proposal['motor_risk']['additional_drivers'] ?? null) ? $proposal['motor_risk']['additional_drivers'] : [];

        if (($proposal['motor_risk']['additional_driver_choice'] ?? null) === 'no') {
            $drivers = [];
            unset($values['additional_driver_name'], $values['additional_driver_date_of_birth']);
        }
        $built = $this->xml->build(
            $values,
            $quotation->customer?->first_name,
            $quotation->customer?->last_name,
            $selections,
            $drivers,
            $allowMissingAbi,
        );

        return [
            'submitted' => false,
            'authorised' => false,
            'request_xml' => null,
            'reason' => 'Motor getQuote is not authorised. The risk document was built locally and was not sent.',
            ...$built,
            'checklist' => $quotation->brand instanceof Brand ? $this->checklist($quotation->brand) : [],
        ];
    }

    /**
     * @return list<array{label: string, confirmed: bool, detail: string}>
     */
    public function checklist(Brand $brand): array
    {
        $lists = $this->lists->targets();
        $stored = 0;

        foreach ($lists as $list) {
            if ($this->enumerations->activeOptions($brand, 'Motor', $list['vt_name']) !== []) {
                $stored++;
            }
        }

        $selectList = $this->settings->accountKey($brand) !== null ? $this->settings->privateCarSelectList() : '';
        $sharedAccount = $this->settings->accountKey($brand) !== null;

        return [
            ['label' => 'RequestorID', 'confirmed' => $this->settings->requestorId($brand) !== '', 'detail' => $sharedAccount
                ? 'Stored on the shared Hosted eQuotes account. It is not shown and it is not a BrokerReference.'
                : 'Stored for this brokerage only. It is not shown and it is not a BrokerReference.'],
            ['label' => 'BrokerReference', 'confirmed' => $this->settings->brokerReference($brand) !== '', 'detail' => 'Required before a quotation can be addressed to a broker arrangement.'],
            ['label' => 'Motor rating activation', 'confirmed' => false, 'detail' => 'Activation for Private Car has not been confirmed for this broker.'],
            ['label' => 'Scheme', 'confirmed' => false, 'detail' => 'getSchemes is documented in Guide v29 section 6.7 and has not been authorised. No scheme code was invented.'],
            ['label' => 'Insurer panel', 'confirmed' => $selectList !== '', 'detail' => $selectList !== ''
                ? ($this->settings->environment() === 'live'
                    ? 'SelectList '.$selectList.' is the Live Motor panel. Lookup, vehicle specification and rating use this same environment.'
                    : 'The Riviera Private Car SelectList is stored in server configuration.')
                : 'No Private Car SelectList is configured. A diagnostic request omits it. A scheme code is not used, and production rating does not use the first list.'],
            ['label' => 'Credentials', 'confirmed' => $this->settings->requestorId($brand) !== '' && $this->settings->brokerReference($brand) !== '', 'detail' => 'Both the RequestorID and the BrokerReference are required.'],
            ['label' => 'Environment', 'confirmed' => $this->settings->addressesMatch(), 'detail' => 'The configured environment is '.$this->settings->environment().'. The WSDL and endpoint use that same environment.'],
            ['label' => 'Enumeration mapping', 'confirmed' => $stored === count($lists), 'detail' => $stored.' of '.count($lists).' named Motor lists have stored values. UQR35 uses the genuine provider list, including the casing Open GI returned. A fixture list is not used.'],
            ['label' => 'Valid risk XML', 'confirmed' => false, 'detail' => 'Plain fields and an ABI code can be validated offline. An answered disclosure without a verified representation blocks a rating request. A schema-valid document is not a rating authorisation.'],
            ['label' => 'Rating authorisation', 'confirmed' => $this->settings->liveQuoteSubmissionAuthorised(), 'detail' => $this->settings->environment() === 'live'
                ? ($this->settings->liveQuoteSubmissionAuthorised()
                    ? 'A Live getQuote is authorised for a genuine customer quotation.'
                    : 'Live Open GI is configured. A Live getQuote has not been authorised, so no quotation is sent.')
                : 'Diagnostic UAT rating is available to an authorised administrator in development. Live rating uses the Live service and a separate submission flag.'],
        ];
    }
}
