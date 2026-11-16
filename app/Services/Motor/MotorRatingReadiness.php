<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesAccountRecords;
use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\HostedQuotes\HostedQuotesMotorQuotePermit;
use App\Integrations\HostedQuotes\HostedQuotesRequestXml;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Integrations\HostedQuotes\HostedQuotesSingleUsePermit;
use App\Models\Brand;
use App\Models\HostedQuoteScheme;

/**
 * Summarises whether one Riviera Motor getQuote can be validated or sent.
 * It does not call Open GI.
 */
class MotorRatingReadiness
{
    public function __construct(
        private MotorRiskXml $xml,
        private MotorFieldMap $fields,
        private HostedQuotesEnumerationService $enumerations,
        private HostedQuotesSettings $settings,
        private HostedQuotesRequestXml $requests,
        private HostedQuotesMotorQuotePermit $permit,
        private MotorAbiFieldRequests $abiRequests,
        private MotorAnswerReview $answers,
        private MotorMakeLookup $makeLookup,
        private HostedQuotesAccountRecords $records,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(Brand $brand): array
    {
        $fictional = $this->answeredFictional($brand);
        $retrieved = 0;
        $makeRetrieved = false;

        foreach (HostedQuotesSingleUsePermit::QUEUE as $name) {
            $summary = $this->enumerations->providerSummary($brand, 'Motor', $name);

            if ($summary['retrieved'] === true) {
                $retrieved++;
            }

            if ($name === 'UQR26') {
                $makeRetrieved = $summary['retrieved'] === true;
            }
        }

        $verified = [];
        $unverified = [];

        foreach ($this->fields->rows() as $row) {
            $mapping = $row['question'].' — '.$row['path'];

            if (str_starts_with($row['status'], 'Unverified')) {
                $unverified[] = $mapping;
            } elseif (str_starts_with($row['status'], 'Verified') || str_starts_with($row['status'], 'Confirmed')) {
                $verified[] = $mapping;
            }
        }

        $requestor = $this->settings->requestorId($brand) !== '';
        $broker = $this->settings->brokerReference($brand) !== '';
        $branch = $this->settings->branch($brand) !== '';
        $schemes = $this->records->schemes($brand)
            ->where('ogi_product', 'Motor')
            ->where('status', 'active')
            ->where('metadata->source', 'provider')
            ->orderBy('vt')
            ->get(['vt', 'scheme_reference', 'description'])
            ->map(fn (HostedQuoteScheme $scheme): array => [
                'vt' => (string) $scheme->vt,
                'code' => $scheme->scheme_reference,
                'description' => (string) $scheme->description,
            ])
            ->all();
        $schemaValid = $fictional['schema_valid'] === true;
        $sharedAccount = $this->settings->accountKey($brand) !== null;
        $selectList = $sharedAccount ? $this->settings->privateCarSelectList() : '';
        $uat = false;
        $offline = match ($fictional['schema_valid']) {
            true => 'Ready for offline validation. Schema-valid — insurer acceptance unverified. The fictional risk document matches the Motor schema. Vehicle/ABICode is omitted. It has not been sent.',
            false => 'Not ready for offline validation. The fictional risk document has not passed the Motor schema.',
            default => 'Offline validation has not been checked. The Motor schema path is not configured.',
        };

        return [
            'offline' => $offline,
            'uat' => 'Not ready for authorised UAT getQuote. No request is sent.',
            'offline_ready' => $schemaValid,
            'uat_ready' => $uat,
            'items' => [
                $this->item('RequestorID', $requestor ? 'Configured' : 'Not configured', $sharedAccount
                    ? 'Stored on the shared Hosted eQuotes account. The value is not shown.'
                    : 'Stored for this brokerage only. The value is not shown.'),
                $this->item('BrokerReference', $broker ? 'Configured' : 'Not configured', 'The configured value is written in BrokerReference. A Vehicle/Owner field lookup using the current value was accepted. The previous value is kept in the encrypted configuration history and is not shown.'),
                $this->item('Branch', $branch ? 'Configured' : 'Not configured', 'Stored for this broker. The getSchemes request and the guide getQuote sample have no Branch element, so it is not sent.'),
                $this->item('Motor rating activation', 'Diagnostic UAT', 'An authorised administrator can request diagnostic UAT Motor rating in development. Production rating stays closed.'),
                $this->item('Scheme', $schemes === [] ? 'Not retrieved' : 'Retrieved, not selected', $schemes === []
                    ? 'getSchemes can list active scheme codes. No scheme is mandatory in the quote request. If SelectList is omitted, Open GI uses the first select list.'
                    : count($schemes).' Motor schemes were returned. None is selected. A historical request sent SelectList 1 and received five insurer outcomes. getSchemes does not say which schemes belong to that list, and that list is not confirmed as the Private Car panel.'),
                $this->item('Quote Id', 'Sample accepted historically', 'Guide v29 section 5.1 calls Quote Id the requestor’s own reference. The guide sample and a historical UAT request both used 99, and that request returned insurer results. No pattern confirming a QTE-RIV reference was found, so that reference is not treated as an accepted Open GI Quote Id.'),
                $this->item('Required provider lists', $retrieved === count(HostedQuotesSingleUsePermit::QUEUE) ? 'Available' : 'Incomplete', $retrieved.' of '.count(HostedQuotesSingleUsePermit::QUEUE).' prepared Motor lists have genuine values for this broker. UQR18 was retrieved for Person/Incident/ClmType. '.($makeRetrieved ? 'UQR26 has genuine make values.' : 'UQR26 has not been retrieved.').' UQR28 and uQRTL have not been retrieved.'),
                $this->item('SelectList', $selectList !== '' ? 'Configured' : 'Not identified', $selectList !== ''
                    ? 'Riviera Private Car SelectList '.$selectList.' is stored in server configuration. It is not a scheme code, and it is not shared with the Motor XML builder.'
                    : 'SelectList is optional. A diagnostic UAT request omits it when HOSTED_QUOTES_RIV_PRIVATE_CAR_SELECT_LIST is empty, and Open GI uses the broker\'s first list. That result stays diagnostic. Production rating does not use the first list. SelectList 1 is not assumed, and a scheme code is not used.'),
                $this->item('Motor XML validation', $schemaValid ? 'Valid' : ($fictional['schema_valid'] === false ? 'Invalid' : 'Not checked'), $this->schemaDetail($fictional['schema_valid'])),
                $this->item('Verified mappings', 'Recorded', count($verified).' mappings can be written from a documented element, an ABI code, or an Open GI short code.'),
                $this->item('Unverified mappings', 'Unresolved', count($unverified).' mappings stay unresolved. An answered one blocks the rating request.'),
                $this->item('Quotation readiness', 'Not ready', 'A live quotation still needs confirmed Motor activation, ABI codes from the prepared field lookups, and a verified representation for every answered disclosure.'),
                $this->item('External request authorisation', $this->permit->armed() ? 'Armed' : 'Not authorised', $this->permit->armed() ? 'A single-use UAT permit is armed. This page does not use it.' : 'The single-use getQuote permit is not armed, and both broad switches stay off.'),
            ],
            'verified' => $verified,
            'unverified' => $unverified,
            'fictional_xml' => $fictional['xml'],
            'fictional_blockers' => $fictional['blockers'],
            'fictional_missing' => $fictional['missing'],
            'request_preview' => $this->requests->redactedMotorQuote('99', $requestor, $broker, $selectList !== '' ? $selectList : null),
            'default_panel' => [
                'prepared' => $sharedAccount && $requestor && $broker && $selectList === '',
                'armed' => false,
                'one_use' => true,
                'production' => false,
                'select_list' => 'omitted',
                'attribution' => 'Technical UAT on the shared Hosted eQuotes account. Open GI has not attributed the quotation to a trading brand.',
            ],
            'answer_review' => $this->answers->rows($brand),
            'make_lookup' => $sharedAccount ? $this->makeLookup->prepared($requestor) + ['retrieved' => $makeRetrieved] : null,
            'request_complete' => $requestor && $broker,
            'schemes_preview' => $this->requests->redactedSchemes($requestor),
            'provider_schemes' => $schemes,
            'abi_requests' => $sharedAccount ? $this->abiRequests->prepared($requestor, $broker) : [],
        ];
    }

    /**
     * @return array{xml: string, blockers: list<string>, missing: list<string>, schema_valid: ?bool, schema_errors: list<string>}
     */
    public function answeredFictional(Brand $brand): array
    {
        $values = [
            'registration' => 'FICT01',
            'year' => '2018',
            'engine_size' => '1598',
            'vehicle_value' => '8000',
            'private_mileage' => '8000',
            'business_mileage' => '0',
            'ncb_years' => '3',
            'postcode' => 'WR2 6NJ',
            'address_line_1' => '1 Example Street',
            'city' => 'Worcester',
            'inception_date' => '2026-12-01',
            'date_of_birth' => '1966-05-01',
            'voluntary_excess' => '100',
        ];
        $selections = [];

        foreach ([
            'fuel' => ['Vehicle/FuelType', 'Petrol'],
            'owner' => ['Vehicle/Owner', 'Proposer'],
            'keeper' => ['Vehicle/Keeper', 'Proposer'],
            'overnight_parking' => ['Vehicle/NightLocation', 'Parked on Drive'],
            'occupation' => ['Person/Occupation/OccType', 'Accountant'],
            'employment_status' => ['Person/Occupation/EmpStat', 'Employed'],
            'marital_status' => ['Person/MaritalStatus', 'Married'],
            'licence_type' => ['Person/LicType', 'Full'],
            'cover_type' => ['Vehicle/CoverType', 'Comprehensive'],
            'vehicle_modified' => ['Vehicle/Modified', 'No'],
            'convictions' => ['Person/HasConvictions', 'No'],
            'claims' => ['Person/HasAccidents', 'No'],
            'insurance_refused' => ['Policy/InsRefused', 'No'],
            'insurance_cancelled' => ['Policy/InsCancelled', 'No'],
            'commuting' => ['Person/Commuting', 'No'],
            'personal_business' => ['Person/PersonalBus', 'No'],
            'employer_business' => ['Person/EmpBus', 'No'],
            'another_business' => ['Person/AnothersBus', 'No'],
            'carriage_of_goods' => ['Person/CarriageOfGoods', 'No'],
            'extended_use' => ['Person/ExtendedUse', 'No'],
        ] as $name => [$path, $description]) {
            $match = $this->enumerations->uniqueFieldDescription($brand, 'Motor', $path, $description);

            if ($match === null) {
                continue;
            }

            $values[$name] = $match['abi_code'];
            $selections[$name] = $match;
        }

        $make = $this->enumerations->uniqueListDescription($brand, 'Motor', 'UQR26', 'FORD');

        if ($make !== null) {
            $values['make'] = $make['vt_code'];
            $selections['make'] = $make;
        }

        $drivers = $this->enumerations->uniqueFieldDescription($brand, 'Motor', 'Vehicle/PermittedDrivers', 'Insured Only');

        if ($drivers !== null) {
            $values['permitted_drivers'] = $drivers['abi_code'];
            $selections['permitted_drivers'] = $drivers;
        }

        $built = $this->xml->build($values, 'Person', 'One', $selections);

        return [
            'xml' => $built['xml'],
            'blockers' => $built['blockers'],
            'missing' => $built['missing'],
            'schema_valid' => $built['schema_valid'],
            'schema_errors' => $built['schema_errors'],
        ];
    }

    /**
     * @return array{xml: string, blockers: list<string>, missing: list<string>, schema_valid: ?bool, schema_errors: list<string>}
     */
    public function fictional(): array
    {
        $built = $this->xml->build([
            'registration' => 'FICT01',
            'year' => '2018',
            'engine_size' => '1598',
            'vehicle_value' => '8000',
            'private_mileage' => '8000',
            'business_mileage' => '0',
            'ncb_years' => '3',
            'postcode' => 'WR2 6NJ',
            'address_line_1' => '1 Example Street',
            'city' => 'Worcester',
            'inception_date' => '2026-12-01',
            'date_of_birth' => '1966-05-01',
            'voluntary_excess' => '100',
        ], 'Person', 'One');

        return [
            'xml' => $built['xml'],
            'blockers' => $built['blockers'],
            'missing' => $built['missing'],
            'schema_valid' => $built['schema_valid'],
            'schema_errors' => $built['schema_errors'],
        ];
    }

    private function schemaDetail(?bool $valid): string
    {
        if ($valid === true) {
            return 'The fictional risk document is valid against HostedQuoteRiskMotor.xsd. Schema validity does not make it a complete rating request.';
        }

        if ($valid === false) {
            return 'The fictional risk document does not validate against the Motor schema.';
        }

        return 'The Motor schema path is not configured, so the fictional document was not checked.';
    }

    /**
     * @return array{label: string, state: string, detail: string}
     */
    private function item(string $label, string $state, string $detail): array
    {
        return [
            'label' => $label,
            'state' => $state,
            'detail' => $detail,
        ];
    }
}
