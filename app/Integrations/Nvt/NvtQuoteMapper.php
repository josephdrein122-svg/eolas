<?php

namespace App\Integrations\Nvt;

/**
 * Builds the NewBusinessQuote document used by fetchPrice.php (Source FQT)
 * and fetchPriceShort.php (Source SQT).
 *
 * Customer answers are mapped onto the confirmed keys. Product TX is unchanged.
 * A full quote does not invent a licence number, title, excess, residency date,
 * occupation code, employment code, legal type, daytime location, or owner.
 */
class NvtQuoteMapper
{
    /**
     * @param  array<string, mixed>  $answers
     * @return array{request: array<string, mixed>, missing: list<string>, unverified_sections: list<string>, unplaced: list<string>, omitted: list<string>}
     */
    public function map(array $answers, ?string $quoteReference, ?string $source): array
    {
        $source = $this->source($source);
        $licenceDate = $this->date($answers['licence_date'] ?? null);
        $dateOfBirth = $this->date($answers['date_of_birth'] ?? null);
        $keptOvernight = $this->scalar($answers['kept_overnight'] ?? null);
        $keeper = $this->scalar($answers['keeper'] ?? null);
        $postcode = $this->scalar($answers['postcode'] ?? null);
        $qualification = $this->scalar($answers['qualification_details'] ?? null);

        $usage = ['DriverID' => '1'];
        $this->put($usage, 'Usage', $answers['usage'] ?? null);
        $this->put($usage, 'TotalMileage', $answers['annual_mileage'] ?? null);

        if (! $this->pleasureOnly($answers['usage'] ?? null)) {
            $this->put($usage, 'BusinessMileage', $answers['business_mileage'] ?? null);
        }

        $policy = ['VehicleID' => '1'];
        $this->put($policy, 'CoverType', $answers['cover_required'] ?? null);
        $this->put($policy, 'VolXS', $answers['voluntary_excess'] ?? null);
        $this->put($policy, 'NCB', $answers['ncb_years'] ?? null);
        $this->put($policy, 'NCBType', $answers['ncb_earned_on'] ?? null);
        $this->put($policy, 'NCBProtected', $this->yesNo($answers['ncb_protected'] ?? null));
        $this->put($policy, 'TaxiLicenceAuthority', $answers['licensing_authority'] ?? null);
        $this->put($policy, 'InceptDate', $this->date($answers['inception_date'] ?? null));
        $policy['PolicyUsages'] = [$usage];

        $vehicle = [
            'VehicleID' => '1',
            'VehicleType' => 'TX',
        ];
        $this->put($vehicle, 'VehicleKeptNight', $keptOvernight);
        $this->put($vehicle, 'VehicleKeptDay', $answers['kept_day'] ?? null);
        $this->put($vehicle, 'VehicleABI', $answers['abi_code'] ?? null);
        $this->put($vehicle, 'Value', $answers['estimated_value'] ?? null);
        $this->put($vehicle, 'LeftHandDrive', $this->leftHandDrive($answers['right_hand_drive'] ?? null));
        $this->put($vehicle, 'Import', $this->yesNo($answers['imported'] ?? null));
        $this->put($vehicle, 'ManufacturedYear', $answers['year'] ?? null);
        $this->put($vehicle, 'Registration', $this->registration($answers['registration'] ?? null));
        $this->put($vehicle, 'VehicleKeptPostcode', $postcode);
        $this->put($vehicle, 'Seats', $answers['seats'] ?? null);
        $this->put($vehicle, 'Keeper', $keeper);
        $this->put($vehicle, 'Owner', $answers['owner'] ?? null);

        $driver = ['RelationshipToProposer' => 'P'];
        $this->put($driver, 'LicenceNumber', $answers['licence_number'] ?? null);
        $this->put($driver, 'LicenceFromDate', $licenceDate);
        $this->put($driver, 'LicenceType', $answers['licence_type'] ?? null);

        if ($qualification !== '') {
            $driver['Qualifications'] = [[
                'Date' => $licenceDate,
                'QualificationCode' => $qualification,
            ]];
        }

        $person = [];
        $this->put($person, 'Title', $answers['title'] ?? null);
        $this->put($person, 'Forename', $answers['first_name'] ?? null);
        $this->put($person, 'Surname', $answers['last_name'] ?? null);
        $this->put($person, 'DateOfBirth', $dateOfBirth);
        $this->put($person, 'Sex', $answers['gender'] ?? null);
        $this->put($person, 'MaritalStatus', $answers['marital_status'] ?? null);
        $this->put($person, 'MainEmploymentCategory', $answers['occupation'] ?? null);
        $this->put($person, 'ResidentDate', $this->date($answers['resident_date'] ?? null));
        $this->put($person, 'MainOccupation', $answers['occupation_code'] ?? null);
        $this->put($person, 'MainEmployment', $answers['employment_code'] ?? null);
        $driver['Person'] = $person;

        $request = ['Product' => 'TX'];
        $this->put($request, 'ExternalReference', $quoteReference);
        $this->put($request, 'ExternalCustomerRef', $quoteReference);
        $this->put($request, 'Source', $source);
        $request['Contact'] = [
            'HouseName' => $this->scalar($answers['address_line_1'] ?? null),
            'HouseNo' => '',
            'Address1' => $this->scalar($answers['address_line_2'] ?? null),
            'Address2' => '',
            'Address3' => $this->scalar($answers['city'] ?? null),
            'Address4' => '',
            'Address5' => '',
            'Postcode' => $postcode,
            'EmailAddress' => $this->scalar($answers['email'] ?? null),
            'TelephoneNumber' => $this->scalar($answers['phone'] ?? null),
        ];
        $request['Policies'] = [$policy];
        $request['Vehicles'] = [$vehicle];
        $request['Drivers'] = [$driver];

        if ($source === 'FQT' && $this->scalar($answers['legal_type'] ?? null) !== '') {
            $request['CompanyDetails'] = [['LegalType' => $this->scalar($answers['legal_type'])]];
        }

        return [
            'request' => $request,
            'missing' => $this->missing($request, $source),
            'unverified_sections' => [],
            'unplaced' => $this->unplaced($answers),
            'omitted' => $this->omitted($request),
        ];
    }

    /**
     * @param  array<string, mixed>  $request
     * @return list<string>
     */
    private function missing(array $request, ?string $source): array
    {
        $paths = [
            'ExternalReference',
            'ExternalCustomerRef',
            'Source',
            'Contact.HouseName',
            'Contact.Address3',
            'Contact.Postcode',
            'Contact.EmailAddress',
            'Contact.TelephoneNumber',
            'Policies.0.NCB',
            'Policies.0.TaxiLicenceAuthority',
            'Policies.0.InceptDate',
            'Vehicles.0.VehicleABI',
            'Vehicles.0.Value',
            'Vehicles.0.ManufacturedYear',
            'Vehicles.0.Registration',
            'Drivers.0.LicenceFromDate',
            'Drivers.0.Person.Forename',
            'Drivers.0.Person.Surname',
            'Drivers.0.Person.DateOfBirth',
        ];

        if ($source === 'FQT') {
            $paths = array_merge($paths, [
                'Policies.0.CoverType',
                'Policies.0.VolXS',
                'Policies.0.NCBType',
                'Policies.0.NCBProtected',
                'Policies.0.PolicyUsages.0.Usage',
                'Policies.0.PolicyUsages.0.TotalMileage',
                'Vehicles.0.VehicleKeptNight',
                'Vehicles.0.VehicleKeptDay',
                'Vehicles.0.LeftHandDrive',
                'Vehicles.0.Import',
                'Vehicles.0.Seats',
                'Vehicles.0.Keeper',
                'Vehicles.0.Owner',
                'Drivers.0.LicenceType',
                'Drivers.0.Person.Title',
                'Drivers.0.Person.Sex',
                'Drivers.0.Person.MaritalStatus',
                'Drivers.0.Person.ResidentDate',
                'Drivers.0.Person.MainOccupation',
                'Drivers.0.Person.MainEmployment',
                'Drivers.0.Person.MainEmploymentCategory',
                'CompanyDetails.0.LegalType',
            ]);
        }

        if ($source === 'SQT') {
            $paths = array_merge($paths, [
                'Policies.0.CoverType',
                'Policies.0.VolXS',
                'Policies.0.NCBType',
                'Policies.0.NCBProtected',
                'Policies.0.PolicyUsages.0.Usage',
                'Policies.0.PolicyUsages.0.TotalMileage',
                'Vehicles.0.VehicleKeptNight',
                'Vehicles.0.LeftHandDrive',
                'Vehicles.0.Import',
                'Vehicles.0.Seats',
                'Vehicles.0.Keeper',
                'Drivers.0.LicenceType',
                'Drivers.0.Qualifications.0.QualificationCode',
                'Drivers.0.Person.Sex',
                'Drivers.0.Person.MaritalStatus',
                'Drivers.0.Person.MainEmploymentCategory',
            ]);
        }

        $missing = [];

        foreach (array_values(array_unique($paths)) as $path) {
            if ($this->valueAt($request, $path) === '') {
                $missing[] = $path;
            }
        }

        return $missing;
    }

    /**
     * @param  array<string, mixed>  $request
     * @return list<string>
     */
    private function omitted(array $request): array
    {
        $omitted = [];

        foreach ([
            'Drivers.0.LicenceNumber' => 'Drivers.LicenceNumber',
            'Drivers.0.Person.Title' => 'Drivers.Person.Title',
            'Drivers.0.Person.ResidentDate' => 'Drivers.Person.ResidentDate',
            'Drivers.0.Person.MainOccupation' => 'Drivers.Person.MainOccupation',
            'Drivers.0.Person.MainEmployment' => 'Drivers.Person.MainEmployment',
            'Policies.0.VolXS' => 'Policies.VolXS',
            'CompanyDetails.0.LegalType' => 'CompanyDetails.LegalType',
        ] as $path => $label) {
            if ($this->valueAt($request, $path) === '') {
                $omitted[] = $label;
            }
        }

        return $omitted;
    }

    /**
     * @param  array<string, mixed>  $answers
     * @return list<string>
     */
    private function unplaced(array $answers): array
    {
        $unplaced = [];

        foreach ([
            'private_mileage',
            'make',
            'model',
            'engine_size',
            'fuel',
            'transmission',
            'qualifications',
            'colour',
            'wheel_plan',
            'vehicle_entry',
            'vehicle_details_source',
            'vehicle_lookup_snapshot',
            'accidents',
            'convictions',
            'convictions_details',
            'claims',
            'medical_conditions',
            'insurance_refused',
            'insurance_cancelled',
        ] as $field) {
            if ($this->scalar($answers[$field] ?? null) !== '') {
                $unplaced[] = $field;
            }
        }

        if ($this->scalar($answers['business_mileage'] ?? null) !== '' && $this->pleasureOnly($answers['usage'] ?? null)) {
            $unplaced[] = 'business_mileage';
        }

        return $unplaced;
    }

    private function pleasureOnly(mixed $usage): bool
    {
        $usage = strtolower(trim((string) $usage));

        return in_array($usage, ['sdp', 'sdpc'], true)
            || str_contains($usage, 'pleasure only')
            || str_contains($usage, 'commuting to a single place of work');
    }

    /**
     * @param  array<string, mixed>  $target
     */
    private function put(array &$target, string $key, mixed $value): void
    {
        $text = $this->scalar($value);

        if ($text !== '') {
            $target[$key] = $text;
        }
    }

    private function scalar(mixed $value): string
    {
        if (! is_scalar($value) || is_bool($value)) {
            return '';
        }

        if (is_float($value)) {
            $value = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        }

        return trim((string) $value);
    }

    private function source(?string $source): ?string
    {
        $source = strtoupper(trim((string) $source));

        return in_array($source, ['SQT', 'FQT'], true) ? $source : null;
    }

    private function date(mixed $value): string
    {
        $text = $this->scalar($value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1 ? $text : '';
    }

    private function registration(mixed $value): string
    {
        return strtoupper(str_replace(' ', '', $this->scalar($value)));
    }

    private function yesNo(mixed $value): string
    {
        return match (strtolower($this->scalar($value))) {
            'yes', 'y' => 'Y',
            'no', 'n' => 'N',
            default => '',
        };
    }

    private function leftHandDrive(mixed $rightHandDrive): string
    {
        return match (strtolower($this->scalar($rightHandDrive))) {
            'yes', 'y' => 'N',
            'no', 'n' => 'Y',
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function valueAt(array $payload, string $path): string
    {
        $value = $payload;

        foreach (explode('.', $path) as $part) {
            if (! is_array($value) || ! array_key_exists($part, $value)) {
                return '';
            }

            $value = $value[$part];
        }

        return $this->scalar($value);
    }
}
