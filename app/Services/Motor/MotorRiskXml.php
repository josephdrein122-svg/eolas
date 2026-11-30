<?php

namespace App\Services\Motor;

use App\Services\Commercial\PostcodePattern;
use DOMDocument;
use DOMElement;

/**
 * Builds a Motor risk document from mappings confirmed by HostedQuoteRiskMotor.xsd
 * and Guide v29. A codeListType field is written with abiCode only. Guide section 3.1
 * shows that form on OccType, and section 3.2 puts an Open GI short code in the element
 * text when the field is not an ABI list. An answered disclosure that cannot be written
 * is returned as a blocker and is not dropped from a future rating request.
 */
class MotorRiskXml
{
    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $selections
     * @param  list<array<string, mixed>>  $additionalDrivers
     * @return array{xml: string, included: list<string>, omitted: list<string>, blockers: list<string>, missing: list<string>, uncertainties: list<string>, schema_valid: ?bool, schema_errors: list<string>}
     */
    public function build(array $values, ?string $firstName = null, ?string $surname = null, array $selections = [], array $additionalDrivers = [], bool $allowMissingAbi = false): array
    {
        $included = [];
        $blockers = [];
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;
        $risk = $document->createElement('Risk');
        $document->appendChild($risk);

        $policy = $document->createElement('Policy');
        $this->date($policy, 'CoverDate', $values['inception_date'] ?? null, 'Policy/CoverDate', $included);
        $this->text($policy, 'VolExcess', $this->number($values['voluntary_excess'] ?? null), 'Policy/VolExcess', $included);
        $this->text($policy, 'TotalVehiclesInHousehold', $this->integer($values['household_vehicles'] ?? null), 'Policy/TotalVehiclesInHousehold', $included);
        $this->abi($policy, 'EverInsured', $values['ever_insured'] ?? null, $selections['ever_insured'] ?? null, 'Policy/EverInsured', 'Previously insured', $included, $blockers);
        $this->abi($policy, 'InsRefused', $values['insurance_refused'] ?? null, $selections['insurance_refused'] ?? null, 'Policy/InsRefused', 'Insurance refused', $included, $blockers);
        $this->abi($policy, 'InsCancelled', $values['insurance_cancelled'] ?? null, $selections['insurance_cancelled'] ?? null, 'Policy/InsCancelled', 'Insurance cancelled', $included, $blockers);
        $this->attach($risk, $policy);

        $person = $document->createElement('Person');
        $this->shortCode($person, 'Title', $values['title'] ?? null, $selections['title'] ?? null, 'Person/Title', 'Title', $included, $blockers);
        $this->abi($person, 'Gender', $values['gender'] ?? null, $selections['gender'] ?? null, 'Person/Gender', 'Gender', $included, $blockers);
        $this->text($person, 'FirstName', $firstName, 'Person/FirstName', $included);
        $this->text($person, 'Surname', $surname, 'Person/Surname', $included);
        $this->date($person, 'DateOfBirth', $values['date_of_birth'] ?? null, 'Person/DateOfBirth', $included);
        $this->text($person, 'Address1', $this->plain($values['address_line_1'] ?? null), 'Person/Address1', $included);
        $this->text($person, 'Address2', $this->plain($values['address_line_2'] ?? null), 'Person/Address2', $included);
        $this->text($person, 'Address3', $this->plain($values['city'] ?? null), 'Person/Address3', $included);
        $this->text($person, 'PostCode', $this->postcode($values['postcode'] ?? null), 'Person/PostCode', $included);
        $this->text($person, 'PrivateMileage', $this->integer($values['private_mileage'] ?? null), 'Person/PrivateMileage', $included);
        $this->text($person, 'BusinessMileage', $this->integer($values['business_mileage'] ?? null), 'Person/BusinessMileage', $included);
        $this->abi($person, 'Commuting', $values['commuting'] ?? null, $selections['commuting'] ?? null, 'Person/Commuting', 'Commuting', $included, $blockers);
        $this->abi($person, 'PersonalBus', $values['personal_business'] ?? null, $selections['personal_business'] ?? null, 'Person/PersonalBus', 'Personal business', $included, $blockers);
        $this->abi($person, 'EmpBus', $values['employer_business'] ?? null, $selections['employer_business'] ?? null, 'Person/EmpBus', 'Employer business', $included, $blockers);
        $this->abi($person, 'AnothersBus', $values['another_business'] ?? null, $selections['another_business'] ?? null, 'Person/AnothersBus', 'Another person\'s business', $included, $blockers);
        $this->abi($person, 'CarriageOfGoods', $values['carriage_of_goods'] ?? null, $selections['carriage_of_goods'] ?? null, 'Person/CarriageOfGoods', 'Carriage of goods', $included, $blockers);
        $this->abi($person, 'ExtendedUse', $values['extended_use'] ?? null, $selections['extended_use'] ?? null, 'Person/ExtendedUse', 'Extended use', $included, $blockers);
        $this->abi($person, 'LicType', $values['licence_type'] ?? null, $selections['licence_type'] ?? null, 'Person/LicType', 'Licence type', $included, $blockers);
        $this->date($person, 'LicDate', $values['licence_date'] ?? null, 'Person/LicDate', $included);
        $this->text($person, 'LicHeld', $this->integer($values['licence_held'] ?? null), 'Person/LicHeld', $included);
        $this->shortCode($person, 'LicUnit', $values['licence_unit'] ?? null, $selections['licence_unit'] ?? null, 'Person/LicUnit', 'Licence duration unit', $included, $blockers);
        $this->abi($person, 'LicCountry', $values['licence_country'] ?? null, $selections['licence_country'] ?? null, 'Person/LicCountry', 'Licence country', $included, $blockers);
        $this->text($person, 'ResPeriod', $this->integer($values['residency_period'] ?? null), 'Person/ResPeriod', $included);
        $this->shortCode($person, 'ResUnit', $values['residency_unit'] ?? null, $selections['residency_unit'] ?? null, 'Person/ResUnit', 'Residency duration unit', $included, $blockers);
        $this->abi($person, 'MaritalStatus', $values['marital_status'] ?? null, $selections['marital_status'] ?? null, 'Person/MaritalStatus', 'Marital status', $included, $blockers);
        $this->abi($person, 'HasAccidents', $values['claims'] ?? null, $selections['claims'] ?? null, 'Person/HasAccidents', 'Claims', $included, $blockers);
        $this->abi($person, 'HasConvictions', $values['convictions'] ?? null, $selections['convictions'] ?? null, 'Person/HasConvictions', 'Convictions', $included, $blockers);

        $occupation = $document->createElement('Occupation');
        $this->abi($occupation, 'EmpStat', $values['employment_status'] ?? null, $selections['employment_status'] ?? null, 'Person/Occupation/EmpStat', 'Employment status', $included, $blockers);
        $this->abi($occupation, 'OccType', $values['occupation'] ?? null, $selections['occupation'] ?? null, 'Person/Occupation/OccType', 'Occupation', $included, $blockers);
        $this->abi($occupation, 'BusType', $values['employer_business_type'] ?? null, $selections['employer_business_type'] ?? null, 'Person/Occupation/BusType', 'Employer\'s business', $included, $blockers);
        $this->abi($occupation, 'FullPart', $values['occupation_full_time'] ?? null, $selections['occupation_full_time'] ?? null, 'Person/Occupation/FullPart', 'Full-time occupation', $included, $blockers);
        $this->attach($person, $occupation);

        $incident = $document->createElement('Incident');
        if ($this->affirmative($values['claims'] ?? null, $selections['claims'] ?? null)) {
            $this->text($incident, 'ClaimValue', $this->number($values['claim_value'] ?? null), 'Person/Incident/ClaimValue', $included);
            $claimSelection = $selections['claim_type'] ?? $selections['claim_details'] ?? null;
            $claimSelection = is_array($claimSelection) ? $claimSelection : null;
            $this->abi($incident, 'ClmType', $claimSelection === null ? null : ($values['claim_type'] ?? $values['claim_details'] ?? null), $claimSelection, 'Person/Incident/ClmType', 'Claim type', $included, $blockers);

            if (! in_array('Person/Incident/ClmType', $included, true)) {
                $blockers[] = 'Claims are answered yes, but this field has no verified claim-type ABI code. The claim is not omitted silently and the rating request stays blocked.';
            }
        }
        $this->attach($person, $incident);

        $conviction = $document->createElement('Conviction');
        if ($this->affirmative($values['convictions'] ?? null, $selections['convictions'] ?? null)) {
            $this->shortCode($conviction, 'OffenceCode', $values['conviction_details'] ?? null, $selections['conviction_details'] ?? null, 'Person/Conviction/OffenceCode', 'Conviction details', $included, $blockers);
        }
        $this->attach($person, $conviction);
        $history = $document->createElement('DrvHistPolicy');
        $this->text($history, 'DrvHistInsurer', $this->plain($values['previous_insurer'] ?? null), 'Person/DrvHistPolicy/DrvHistInsurer', $included);
        $this->attach($person, $history);
        $this->attach($risk, $person);

        $vehicle = $document->createElement('Vehicle');
        $this->text($vehicle, 'Registration', $this->plain($values['registration'] ?? null), 'Vehicle/Registration', $included);
        $this->shortCode($vehicle, 'Make', $values['make'] ?? null, $selections['make'] ?? null, 'Vehicle/Make', 'Make', $included, $blockers);
        $this->vehicleCode($vehicle, $values, $selections, $included, $blockers, $allowMissingAbi);
        $this->abi($vehicle, 'PermittedDrivers', $values['permitted_drivers'] ?? null, $selections['permitted_drivers'] ?? null, 'Vehicle/PermittedDrivers', 'Permitted drivers', $included, $blockers);
        $this->text($vehicle, 'YearManufacture', $this->year($values['year'] ?? null), 'Vehicle/YearManufacture', $included);
        $this->text($vehicle, 'EstimatedValue', $this->number($values['vehicle_value'] ?? null), 'Vehicle/EstimatedValue', $included);
        $this->text($vehicle, 'EngineSize', $this->integer($values['engine_size'] ?? null), 'Vehicle/EngineSize', $included);
        $this->text($vehicle, 'Seats', $this->integer($values['seats'] ?? null), 'Vehicle/Seats', $included);
        $this->text($vehicle, 'OvernightPostCode', $this->postcode($values['overnight_postcode'] ?? null), 'Vehicle/OvernightPostCode', $included);
        $this->abi($vehicle, 'HasSecurity', $values['has_security'] ?? null, $selections['has_security'] ?? null, 'Vehicle/HasSecurity', 'Security device', $included, $blockers);
        $this->abi($vehicle, 'AlarmSecurityFitted', $values['alarm_fitted'] ?? null, $selections['alarm_fitted'] ?? null, 'Vehicle/AlarmSecurityFitted', 'Alarm fitted by', $included, $blockers);
        $this->abi($vehicle, 'ImmobSecurityFitted', $values['immobiliser_fitted'] ?? null, $selections['immobiliser_fitted'] ?? null, 'Vehicle/ImmobSecurityFitted', 'Immobiliser fitted by', $included, $blockers);
        $this->abi($vehicle, 'TrackerSecurityFitted', $values['tracker_fitted'] ?? null, $selections['tracker_fitted'] ?? null, 'Vehicle/TrackerSecurityFitted', 'Tracker fitted by', $included, $blockers);
        $this->abi($vehicle, 'AlarmSecurityMake', $values['alarm_make'] ?? null, $selections['alarm_make'] ?? null, 'Vehicle/AlarmSecurityMake', 'Alarm make', $included, $blockers);
        $this->abi($vehicle, 'ImmobSecurityMake', $values['immobiliser_make'] ?? null, $selections['immobiliser_make'] ?? null, 'Vehicle/ImmobSecurityMake', 'Immobiliser make', $included, $blockers);
        $this->abi($vehicle, 'TrackerSecurityMake', $values['tracker_make'] ?? null, $selections['tracker_make'] ?? null, 'Vehicle/TrackerSecurityMake', 'Tracker make', $included, $blockers);
        $this->abi($vehicle, 'Transmission', $values['transmission'] ?? null, $selections['transmission'] ?? null, 'Vehicle/Transmission', 'Transmission', $included, $blockers);
        $this->text($vehicle, 'NCBYears', $this->integer($values['ncb_years'] ?? null), 'Vehicle/NCBYears', $included);
        $this->abi($vehicle, 'NCBProtected', $values['ncb_protected'] ?? null, $selections['ncb_protected'] ?? null, 'Vehicle/NCBProtected', 'No-claims protection', $included, $blockers);
        $this->abi($vehicle, 'NCBCountry', $values['ncb_country'] ?? null, $selections['ncb_country'] ?? null, 'Vehicle/NCBCountry', 'No-claims country', $included, $blockers);
        $this->abi($vehicle, 'NCBType', $values['ncb_type'] ?? null, $selections['ncb_type'] ?? null, 'Vehicle/NCBType', 'No-claims type', $included, $blockers);
        $this->abi($vehicle, 'FuelType', $values['fuel'] ?? null, $selections['fuel'] ?? null, 'Vehicle/FuelType', 'Fuel', $included, $blockers);
        $this->abi($vehicle, 'Owner', $values['owner'] ?? null, $selections['owner'] ?? null, 'Vehicle/Owner', 'Registered owner', $included, $blockers);
        $this->abi($vehicle, 'Keeper', $values['keeper'] ?? null, $selections['keeper'] ?? null, 'Vehicle/Keeper', 'Registered keeper', $included, $blockers);
        $this->abi($vehicle, 'NightLocation', $values['overnight_parking'] ?? null, $selections['overnight_parking'] ?? null, 'Vehicle/NightLocation', 'Overnight parking', $included, $blockers);
        $this->abi($vehicle, 'CoverType', $values['cover_type'] ?? null, $selections['cover_type'] ?? null, 'Vehicle/CoverType', 'Cover', $included, $blockers);
        $this->abi($vehicle, 'Modified', $values['vehicle_modified'] ?? null, $selections['vehicle_modified'] ?? null, 'Vehicle/Modified', 'Vehicle modified', $included, $blockers);
        $modification = $document->createElement('Modification');
        if ($this->affirmative($values['vehicle_modified'] ?? null, $selections['vehicle_modified'] ?? null)) {
            $this->shortCode($modification, 'Description', $values['modification_details'] ?? null, $selections['modification_details'] ?? null, 'Vehicle/Modification/Description', 'Modification details', $included, $blockers);
        }
        $this->attach($vehicle, $modification);
        $this->attach($risk, $vehicle);

        $missing = [];
        $uncertainties = [];
        $this->gaps($values, $selections, $firstName, $surname, $additionalDrivers, $included, $blockers, $missing, $uncertainties);
        $validation = $this->validate($document);

        return [
            'xml' => $document->saveXML() ?: '',
            'included' => $included,
            'omitted' => [
                'Daytime location and annual mileage have no element in the Motor schema.',
                'The vt attribute is not written. Guide v29 section 3.1 uses abiCode, and vtName is not required in the risk XML.',
                'A list retrieved by name returns vt, vtDescription and vtCode. Guide v29 section 6.1.2 says that request does not return ABI codes.',
            ],
            'blockers' => $blockers,
            'missing' => $missing,
            'uncertainties' => $uncertainties,
            'schema_valid' => $validation['valid'],
            'schema_errors' => $validation['errors'],
        ];
    }

    /**
     * @param  list<string>  $included
     * @param  list<string>  $blockers
     */
    private function abi(DOMElement $parent, string $name, mixed $value, mixed $selection, string $path, string $question, array &$included, array &$blockers): void
    {
        $abi = is_array($selection) ? trim((string) ($selection['abi_code'] ?? '')) : '';
        $selected = is_array($selection) && ($abi !== '' || trim((string) ($selection['vt_code'] ?? '')) !== '' || trim((string) ($selection['vt'] ?? '')) !== '');

        if (! $this->answered($value) && ! $selected) {
            return;
        }

        if ($abi === '') {
            $blockers[] = $question.' is answered, but it has no ABI code from the '.$path.' lookup. Confirm a value from that field list. The answer is not written and the rating request stays blocked.';

            return;
        }

        $element = $parent->ownerDocument?->createElement($name);

        if (! $element instanceof DOMElement) {
            return;
        }

        $element->setAttribute('abiCode', $abi);
        $parent->appendChild($element);
        $included[] = $path;
    }

    /**
     * @param  list<string>  $included
     * @param  list<string>  $blockers
     */
    private function shortCode(DOMElement $parent, string $name, mixed $value, mixed $selection, string $path, string $question, array &$included, array &$blockers): void
    {
        $code = is_array($selection) ? trim((string) ($selection['vt_code'] ?? '')) : '';

        if (! $this->answered($value) && $code === '') {
            return;
        }

        if ($code === '') {
            $blockers[] = $question.' is answered, but it has no Open GI short code. Guide v29 section 3.2 puts that code in the element text, so the answer is not written and the rating request stays blocked.';

            return;
        }

        $this->text($parent, $name, $code, $path, $included);
    }

    /**
     * @param  list<array<string, mixed>>  $additionalDrivers
     * @param  list<string>  $included
     * @param  list<string>  $blockers
     * @param  list<string>  $missing
     * @param  list<string>  $uncertainties
     */
    private function gaps(array $values, array $selections, ?string $firstName, ?string $surname, array $additionalDrivers, array $included, array &$blockers, array &$missing, array &$uncertainties): void
    {
        foreach ([
            'inception_date' => 'Policy start date',
            'postcode' => 'Postcode',
            'date_of_birth' => 'Date of birth',
            'registration' => 'Registration',
            'permitted_drivers' => 'Permitted drivers',
            'commuting' => 'Commuting',
            'personal_business' => 'Personal business',
            'employer_business' => 'Employer business',
            'another_business' => 'Another person\'s business',
            'carriage_of_goods' => 'Carriage of goods',
            'extended_use' => 'Extended use',
            'fuel' => 'Fuel',
            'owner' => 'Registered owner',
            'keeper' => 'Registered keeper',
            'overnight_parking' => 'Overnight parking',
            'occupation' => 'Occupation',
            'employment_status' => 'Employment status',
            'marital_status' => 'Marital status',
            'licence_type' => 'Licence type',
            'cover_type' => 'Cover',
            'vehicle_modified' => 'Vehicle modified',
            'convictions' => 'Convictions',
            'claims' => 'Claims',
            'insurance_refused' => 'Insurance refused',
            'insurance_cancelled' => 'Insurance cancelled',
        ] as $name => $label) {
            if (! $this->answered($values[$name] ?? null)) {
                $missing[] = $label.' is not answered.';
            }
        }

        if ($this->plain($firstName) === null) {
            $missing[] = 'First name is not answered.';
        }

        if ($this->plain($surname) === null) {
            $missing[] = 'Surname is not answered.';
        }

        foreach ([
            'conviction_date' => 'Conviction date is answered. The guide risk sample does not show its format, so it is not written.',
            'claim_date' => 'Claim date is answered. ClaimDate is a string and the guide risk sample does not show its format, so it is not written.',
            'disclosures' => 'Underwriting disclosures are answered. No verified element is documented, so the text is not written.',
            'licence_number' => 'Licence number is answered. The Motor schema has no licence-number element, so it is not written.',
        ] as $name => $reason) {
            if ($this->answered($values[$name] ?? null)) {
                $blockers[] = $reason.' The rating request stays blocked.';
            }
        }

        if ($this->employmentNeedsBusiness($values, $selections)) {
            if (! in_array('Person/Occupation/BusType', $included, true)) {
                $missing[] = 'Employer\'s business is not answered. An employed proposer needs the Open GI business type before a rating request is sent.';
            }

            if (! in_array('Person/Occupation/FullPart', $included, true)) {
                $missing[] = 'Full-time or part-time occupation is not answered. An employed proposer needs that answer before a rating request is sent.';
            }
        }

        $profession = trim((string) ($values['sporting_profession'] ?? ''));

        if (strtolower($profession) === 'other') {
            $profession = trim((string) ($values['sporting_profession_other'] ?? ''));
        }

        if ($this->answered($profession) && ! $this->negative($profession)) {
            $uncertainties[] = 'Sporting profession is "'.$profession.'". It stays on the quotation and the occupation is unchanged. Open GI Motor has no documented element for a sporting profession, so this diagnostic request does not include it. The UAT result stays diagnostic and is not a customer-ready offer until the insurer confirms how professional sporting activity should be disclosed.';
        }

        $this->legacyUsage($values, $blockers);

        if ($this->affirmative($values['convictions'] ?? null) && ! $this->answered($values['conviction_details'] ?? null)) {
            $missing[] = 'Conviction details are not answered.';
        }

        if ($this->affirmative($values['vehicle_modified'] ?? null) && ! $this->answered($values['modification_details'] ?? null)) {
            $missing[] = 'Modification details are not answered.';
        }

        if ($this->answered($values['claim_details'] ?? null) && ! $this->affirmative($values['claims'] ?? null) && ! in_array('Person/Incident/ClmType', $included, true)) {
            $blockers[] = 'Claim type is answered, but it has no ABI code from the Person/Incident/ClmType lookup. The note is not written and the rating request stays blocked.';
        }

        if ($this->answered($values['medical_details'] ?? null) || (is_string($values['medical_condition'] ?? null) && $values['medical_condition'] === 'yes')) {
            $blockers[] = 'A medical condition is disclosed. Person/Medical is a group of separate questions. DiabControl uses UQR46, WhichArm and WhichLeg use UQR36, and the other medical elements name ABI list 100. Those field paths have not been retrieved, so the disclosure is not written and the rating request stays blocked.';
        }

        $namedDriver = ($values['additional_driver_choice'] ?? null) !== 'no'
            && ($this->answered($values['additional_driver_name'] ?? null) || $additionalDrivers !== []);

        if ($namedDriver) {
            $split = $additionalDrivers !== [] && ! $this->answered($values['additional_driver_name'] ?? null);

            foreach ($additionalDrivers as $driver) {
                if (! is_array($driver) || trim((string) ($driver['first_name'] ?? '')) === '' || trim((string) ($driver['surname'] ?? '')) === '') {
                    $split = false;
                }
            }

            $blockers[] = $split
                ? 'An additional driver is recorded with a separate first name and surname. RelationshipToProp uses ABI list 19 and UQR13, which has not been retrieved, so the driver is not written and the rating request stays blocked.'
                : 'An additional driver is recorded. A combined name is not split into FirstName and Surname, so the driver is not written and the rating request stays blocked.';
        }
    }

    /**
     * @param  list<string>  $included
     */
    private function text(DOMElement $parent, string $name, ?string $value, string $path, array &$included): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $element = $parent->ownerDocument?->createElement($name);

        if (! $element instanceof DOMElement) {
            return;
        }

        $element->appendChild($parent->ownerDocument->createTextNode($value));
        $parent->appendChild($element);
        $included[] = $path;
    }

    /**
     * @param  list<string>  $included
     */
    private function date(DOMElement $parent, string $name, mixed $value, string $path, array &$included): void
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if (! $date instanceof \DateTimeImmutable || $date->format('Y-m-d') !== $value) {
            return;
        }

        $this->text($parent, $name, $date->format('d/m/Y'), $path, $included);
    }

    private function attach(DOMElement $parent, DOMElement $child): void
    {
        if ($child->childNodes->length > 0 || $child->hasAttributes()) {
            $parent->appendChild($child);
        }
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $blockers
     */
    private function legacyUsage(array $values, array &$blockers): void
    {
        if (! $this->answered($values['usage'] ?? null)) {
            return;
        }

        $paths = ['commuting', 'personal_business', 'employer_business', 'another_business', 'carriage_of_goods', 'extended_use'];

        foreach ($paths as $path) {
            if (! $this->answered($values[$path] ?? null)) {
                $blockers[] = 'The earlier vehicle-usage answer is still stored. The six usage questions are not all answered, so it is not written. The rating request stays blocked.';

                return;
            }
        }

        $usage = trim((string) $values['usage']);
        $yes = function (string $name) use ($values): bool {
            return $this->affirmative($values[$name] ?? null);
        };
        $business = $yes('personal_business') || $yes('employer_business') || $yes('another_business') || $yes('carriage_of_goods');
        $conflict = match ($usage) {
            'social' => $yes('commuting') || $business || $yes('extended_use'),
            'commuting' => ! $yes('commuting') || $business || $yes('extended_use'),
            'business' => ! $business || $yes('commuting') || $yes('extended_use'),
            default => true,
        };

        if ($conflict) {
            $blockers[] = 'The earlier vehicle-usage answer does not match the six usage questions. Those questions are the answers that would be sent. The older answer is kept and has not been treated as the same disclosure. The rating request stays blocked until the answers agree.';
        }
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $selections
     * @param  list<string>  $included
     * @param  list<string>  $blockers
     */
    private function vehicleCode(DOMElement $vehicle, array $values, array $selections, array &$included, array &$blockers, bool $allowMissingAbi = false): void
    {
        $selection = $selections['vehicle_abi_code'] ?? null;
        $identifier = is_array($selection) ? trim((string) ($selection['identifier'] ?? '')) : '';
        $specification = app(OpenGiVehicleSelection::class)->specification($identifier);
        $code = is_array($specification) ? (string) $specification['abi_code'] : '';
        $verified = is_array($selection)
            && is_array($specification)
            && ($selection['provider_code'] ?? false) === true
            && ($selection['abi_code'] ?? '') === $code
            && $code !== ''
            && $code !== $identifier
            && $code !== trim((string) ($values['model'] ?? ''));

        if ($verified) {
            $this->text($vehicle, 'ABICode', $code, 'Vehicle/ABICode', $included);
            $doors = trim((string) ($specification['doors'] ?? ''));

            if (preg_match('/^[1-9]$/', $doors) === 1) {
                $this->text($vehicle, 'Doors', $doors, 'Vehicle/Doors', $included);
            }

            $type = trim((string) ($specification['type'] ?? ''));

            if ($type !== '' && ! str_contains($type, '<') && mb_strlen($type) <= 40) {
                $this->text($vehicle, 'Type', $type, 'Vehicle/Type', $included);
            }

            return;
        }

        if ($allowMissingAbi) {
            return;
        }

        $blockers[] = 'No verified vehicle ABI code is stored. Open GI error 3011 rejected a request that omitted Vehicle/ABICode because no car code was entered. The model name is kept and is not copied into that element. The rating request stays blocked.';
    }

    private function negative(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $normalised = strtolower(trim($value));
        $normalised = trim($normalised, " \t\n\r\0\x0B.");

        return in_array($normalised, ['no', 'none', 'n', 'na', 'n/a', 'not applicable', 'not a sporting profession', 'none applicable'], true);
    }

    private function answered(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    /**
     * Employment statuses from the retrieved EmpStat list that describe a job with an employer or a business.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $selections
     */
    private function employmentNeedsBusiness(array $values, array $selections): bool
    {
        $selection = is_array($selections['employment_status'] ?? null) ? $selections['employment_status'] : [];
        $abi = strtoupper(trim((string) ($selection['abi_code'] ?? $values['employment_status'] ?? '')));

        return in_array($abi, ['E', 'T', 'D', 'S', 'C', 'K', 'L', 'V', 'M', 'Q'], true)
            || in_array(strtolower(trim((string) ($values['employment_status'] ?? ''))), ['employed', 'self_employed'], true);
    }

    private function affirmative(mixed $value, mixed $selection = null): bool
    {
        if (is_array($selection) && (string) ($selection['vt_code'] ?? '') === 'Y') {
            return true;
        }

        return is_string($value) && in_array($value, ['yes', 'Y'], true);
    }

    private function plain(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Open GI accepts a UK postcode with the inward code separated by one space.
     * The saved answer is left unchanged.
     */
    private function postcode(mixed $value): ?string
    {
        $plain = $this->plain($value);

        if ($plain === null) {
            return null;
        }

        return PostcodePattern::normalize($plain);
    }

    private function number(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (! is_string($value) || ! is_numeric(trim($value))) {
            return null;
        }

        return trim($value);
    }

    private function integer(mixed $value): ?string
    {
        $number = $this->number($value);

        if ($number === null || ! preg_match('/^\d+$/', $number)) {
            return null;
        }

        return $number;
    }

    private function year(mixed $value): ?string
    {
        $number = $this->integer($value);

        if ($number === null || ! preg_match('/^\d{4}$/', $number)) {
            return null;
        }

        return $number;
    }

    /**
     * @return array{valid: ?bool, errors: list<string>}
     */
    private function validate(DOMDocument $document): array
    {
        $path = (string) config('integrations.providers.hosted_quotes.motor_xsd', '');

        if ($path === '' || ! is_file($path)) {
            return ['valid' => null, 'errors' => ['The Motor XSD is not available, so this risk was not validated. Set HOSTED_QUOTES_MOTOR_XSD to the HostedQuoteRiskMotor schema file.']];
        }

        $previous = libxml_use_internal_errors(true);
        $valid = $document->schemaValidate($path);
        $errors = [];

        foreach (libxml_get_errors() as $error) {
            $location = $error->line > 0 ? 'Line '.$error->line.', column '.$error->column.': ' : '';
            $errors[] = $location.trim($error->message);
        }

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return ['valid' => $valid, 'errors' => $errors];
    }
}
