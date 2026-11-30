<?php

namespace App\Integrations\Nvt;

use InvalidArgumentException;

/**
 * Builds a Private Car NewBusinessQuote only from confirmed configuration and
 * plain saved answers. It does not call NVT and it does not use product TX.
 */
class PrivateCarNvtMapper
{
    /**
     * @param  array<string, mixed>  $answers
     * @return array{request: array<string, mixed>, missing: list<string>, unplaced: list<string>, disclosure: ?string}
     */
    public function map(array $answers): array
    {
        $product = $this->configured('integrations.providers.nvt.private_car.product_code');
        $vehicleType = $this->configured('integrations.providers.nvt.private_car.vehicle_type');
        $source = $this->configured('integrations.providers.nvt.private_car.source');
        $activated = (bool) config('integrations.providers.nvt.private_car.activated', false);

        if ($product === '' || strcasecmp($product, 'TX') === 0 || $vehicleType === '' || strcasecmp($vehicleType, 'TX') === 0 || $source === '' || $this->taxiSource($source) || ! $activated) {
            throw new InvalidArgumentException('Private Car has no confirmed NVT product mapping. No request is built, and the Taxi product TX is not used.');
        }

        if (strcasecmp($product, 'MV') === 0) {
            $answers = app(PrivateCarNvtLists::class)->apply($answers);
        }

        $reference = $this->text($answers['quote_reference'] ?? null);
        $customerReference = $this->text($answers['customer_reference'] ?? null);
        $postcode = $this->text($answers['postcode'] ?? null);
        $abi = $this->text($answers['nvt_abi_code'] ?? null);
        $usage = $this->code($answers['nvt_usage_code'] ?? null);
        $policy = ['VehicleID' => '1'];
        $this->put($policy, 'CoverType', $this->code($answers['nvt_cover_code'] ?? null));
        $this->put($policy, 'VolXS', $answers['voluntary_excess'] ?? null);
        $this->put($policy, 'NCB', $answers['ncb_years'] ?? null);
        $this->put($policy, 'NCBProtected', $this->flag($answers['ncb_protected'] ?? null));
        $this->put($policy, 'InceptDate', $this->date($answers['inception_date'] ?? null));
        $policyUsage = strcasecmp($product, 'MV') === 0 ? [] : ['DriverID' => '1'];
        $this->put($policyUsage, 'Usage', $usage);
        $this->put($policyUsage, 'TotalMileage', $answers['annual_mileage'] ?? $answers['private_mileage'] ?? null);
        $this->put($policyUsage, 'BusinessMileage', $answers['business_mileage'] ?? null);
        $this->put($policyUsage, 'DriverUsageFrequency', $this->code($answers['nvt_usage_frequency_code'] ?? null));
        $policy['PolicyUsages'] = [$policyUsage];

        $vehicle = ['VehicleID' => '1'];
        $this->put($vehicle, 'VehicleType', $vehicleType);
        $this->put($vehicle, 'VehicleABI', $abi);
        $this->put($vehicle, 'Value', $answers['vehicle_value'] ?? null);
        $this->put($vehicle, 'ManufacturedYear', $answers['year'] ?? null);
        $this->put($vehicle, 'Registration', $this->registration($answers['registration'] ?? null));
        $this->put($vehicle, 'Seats', $this->seats($answers['seats'] ?? null));
        $this->put($vehicle, 'LeftHandDrive', $this->flag($answers['left_hand_drive'] ?? null));
        $this->put($vehicle, 'Import', $this->flag($answers['imported'] ?? null));
        $this->put($vehicle, 'VehicleKeptPostcode', $postcode);
        $this->put($vehicle, 'VehicleKeptNight', $this->code($answers['nvt_kept_night_code'] ?? null));
        $this->put($vehicle, 'VehicleKeptDay', $this->code($answers['nvt_kept_day_code'] ?? null));
        $this->put($vehicle, 'Keeper', $this->code($answers['nvt_keeper_code'] ?? null));
        $this->put($vehicle, 'Owner', $this->code($answers['nvt_owner_code'] ?? null));

        $person = [];
        $this->put($person, 'Title', $this->code($answers['nvt_title_code'] ?? $answers['title'] ?? null));
        $this->put($person, 'Forename', $answers['first_name'] ?? null);
        $this->put($person, 'Surname', $answers['last_name'] ?? null);
        $this->put($person, 'DateOfBirth', $this->date($answers['date_of_birth'] ?? null));
        $this->put($person, 'ResidentsSinceBirth', $this->flag($answers['residents_since_birth'] ?? null));
        $this->put($person, 'ResidentDate', $this->date($answers['resident_date'] ?? null));
        $this->put($person, 'Sex', $this->code($answers['nvt_sex_code'] ?? null));
        $this->put($person, 'MaritalStatus', $this->code($answers['nvt_marital_code'] ?? null));
        $this->put($person, 'MainOccupation', $this->code($answers['nvt_occupation_code'] ?? null));
        $this->put($person, 'MainEmployment', $this->code($answers['nvt_employment_code'] ?? null));
        $this->put($person, 'MainEmploymentCategory', $this->code($answers['nvt_employment_category_code'] ?? null));
        $this->put($person, 'HomeOwner', $this->code($answers['nvt_homeowner_code'] ?? null));
        $driver = ['DriverID' => '1', 'MainUser' => 'Y'];
        $driver['RelationshipToProposer'] = $this->code($answers['nvt_relationship_code'] ?? null) !== ''
            ? $this->code($answers['nvt_relationship_code'] ?? null)
            : 'P';
        $this->put($driver, 'LicenceFromDate', $this->date($answers['licence_date'] ?? null));
        $this->put($driver, 'LicenceType', $this->code($answers['nvt_licence_code'] ?? null));
        $this->put($driver, 'MedicalOnLicence', $this->flag($answers['medical_condition'] ?? $answers['medical_on_licence'] ?? null));
        $this->put($driver, 'NonRTAConvictions', $this->flag($answers['non_rta_convictions'] ?? null));
        $this->put($driver, 'EverBeenRefusedInsurance', $this->flag($answers['insurance_refused'] ?? null));
        $driverPerson = $person;
        $this->put($driverPerson, 'Smoker', $this->flag($answers['smoker'] ?? null));
        $this->put($driverPerson, 'AnyChildrenUnder16', $this->flag($answers['children_under_16'] ?? null));
        $driver['Person'] = $driverPerson;

        $request = ['Product' => $product];
        $this->put($request, 'Intermediary', $this->configured('integrations.providers.nvt.private_car.intermediary'));
        $this->put($request, 'ExternalReference', $reference);
        $this->put($request, 'ExternalCustomerRef', $customerReference !== '' ? $customerReference : $reference);
        $this->put($request, 'Source', $source);
        $motor = strcasecmp($product, 'MV') === 0;
        $request['Contact'] = $motor ? [
            'HouseName' => $this->text($answers['house_name'] ?? null),
            'HouseNo' => $this->text($answers['house_number'] ?? null),
            'Address1' => $this->text($answers['address_line_1'] ?? null),
            'Address2' => $this->text($answers['address_line_2'] ?? null),
            'Address3' => $this->text($answers['city'] ?? null),
            'Address4' => '',
            'Address5' => '',
            'Postcode' => $postcode,
            'EmailAddress' => $this->text($answers['email'] ?? null),
            'TelephoneNumber' => $this->text($answers['phone'] ?? null),
        ] : [
            'HouseName' => $this->text($answers['address_line_1'] ?? null),
            'HouseNo' => '',
            'Address1' => $this->text($answers['address_line_2'] ?? null),
            'Address2' => '',
            'Address3' => $this->text($answers['city'] ?? null),
            'Address4' => '',
            'Address5' => '',
            'Postcode' => $postcode,
            'EmailAddress' => $this->text($answers['email'] ?? null),
            'TelephoneNumber' => $this->text($answers['phone'] ?? null),
        ];
        if ($motor) {
            $request['Policyholder'] = $person;
        }
        $request['Policies'] = [$policy];
        $request['Vehicles'] = [$vehicle];
        $request['Drivers'] = [$driver];

        return [
            'request' => $request,
            'missing' => $this->missing($request, $answers),
            'unplaced' => $this->unplaced($answers),
            'disclosure' => $this->disclosure($answers['sporting_profession'] ?? null),
        ];
    }

    /**
     * @return list<string>
     */
    public function configurationGaps(): array
    {
        $gaps = [];
        $product = $this->configured('integrations.providers.nvt.private_car.product_code');
        $vehicleType = $this->configured('integrations.providers.nvt.private_car.vehicle_type');
        $source = $this->configured('integrations.providers.nvt.private_car.source');

        if ($product === '' || strcasecmp($product, 'TX') === 0) {
            $gaps[] = 'NVT Private Car product code is not confirmed. The stored quotation product is MV. Taxi product TX is not used.';
        }

        if ($vehicleType === '' || strcasecmp($vehicleType, 'TX') === 0) {
            $gaps[] = 'NVT Private Car vehicle type is not confirmed. The stored quotation vehicle type is PC. Taxi vehicle type TX is not used.';
        }

        if ($source === '') {
            $gaps[] = 'NVT Private Car quote source is not confirmed. The stored quotation source is GCTM. Taxi sources FQT and SQT are not used.';
        } elseif ($this->taxiSource($source)) {
            $gaps[] = 'The configured Private Car source is a Taxi or courier source. It is not used.';
        }

        if (! (bool) config('integrations.providers.nvt.private_car.activated', false)) {
            $gaps[] = 'Private Car UAT sending is switched off. No request is sent.';
        }

        if ((string) config('integrations.providers.nvt.environment', 'uat') === 'live') {
            $gaps[] = 'Live NVT Private Car rating is not authorised. No request is sent.';
        }

        return $gaps;
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $answers
     * @return list<string>
     */
    private function missing(array $request, array $answers): array
    {
        $missing = [];

        foreach ([
            'ExternalReference' => 'Quotation reference',
            'Source' => 'NVT Private Car source',
            'Contact.HouseName' => 'Address line 1',
            'Contact.Address3' => 'Town or city',
            'Contact.Postcode' => 'Postcode',
            'Contact.EmailAddress' => 'Email address',
            'Contact.TelephoneNumber' => 'Telephone number',
            'Policies.0.InceptDate' => 'Policy start date',
            'Policies.0.NCB' => 'No-claims bonus',
            'Policies.0.CoverType' => 'Cover has no confirmed NVT code. The saved cover answer is kept.',
            'Policies.0.PolicyUsages.0.Usage' => 'Vehicle usage has no confirmed NVT code. The saved usage answers are kept.',
            'Vehicles.0.VehicleABI' => 'NVT ABI code',
            'Vehicles.0.Value' => 'Vehicle value',
            'Vehicles.0.ManufacturedYear' => 'Year of manufacture',
            'Vehicles.0.Registration' => 'Registration',
            'Drivers.0.LicenceFromDate' => 'Licence held from',
            'Drivers.0.LicenceType' => 'Driving licence has no confirmed NVT code. The saved licence answer is kept.',
            'Drivers.0.Person.Forename' => 'First name',
            'Drivers.0.Person.Surname' => 'Surname',
            'Drivers.0.Person.DateOfBirth' => 'Date of birth',
            'Drivers.0.Person.MainOccupation' => 'Occupation has no confirmed NVT code. The saved occupation is kept.',
            'Drivers.0.Person.MainEmployment' => 'Employment has no confirmed NVT code. The saved employment answer is kept.',
            'Drivers.0.Person.MainEmploymentCategory' => 'Employment status has no matching MV code. The saved employment answer is kept.',
        ] as $path => $label) {
            if ($this->valueAt($request, $path) !== '') {
                continue;
            }

            if ($path === 'Contact.HouseName' && $this->valueAt($request, 'Contact.Address1') !== '') {
                continue;
            }

            if ($path === 'Contact.TelephoneNumber' && strcasecmp($this->configured('integrations.providers.nvt.private_car.product_code'), 'MV') === 0) {
                continue;
            }

            if ($this->enumerationMissingIsAcceptable($path)) {
                continue;
            }

            $missing[] = $label;
        }

        if ($this->affirmative($answers['claims'] ?? null)) {
            $missing[] = 'Claims are answered yes. NVT has no documented Private Car claims element, so the quotation is not sent.';
        }

        if ($this->affirmative($answers['convictions'] ?? null)) {
            $missing[] = 'Convictions are answered yes. NVT has no documented Private Car conviction element, so the quotation is not sent.';
        }

        if (($answers['additional_driver_choice'] ?? null) === 'yes') {
            $missing[] = 'An additional driver is recorded. NVT has no documented Private Car additional-driver contract, so the driver is not sent.';
        }

        if ($this->text($answers['abi_source'] ?? null) !== '' && $this->text($answers['abi_source'] ?? null) !== 'nvt') {
            $missing[] = 'The stored ABI code is not from NVT. It is not sent.';
        }

        if (strcasecmp($this->configured('integrations.providers.nvt.private_car.product_code'), 'MV') === 0) {
            foreach ([
                'Policyholder.Sex' => 'Sex',
                'Policyholder.MaritalStatus' => 'Marital status',
                'Policyholder.HomeOwner' => 'Homeowner',
                'Policyholder.ResidentsSinceBirth' => 'Resident since birth',
                'Policies.0.PolicyUsages.0.BusinessMileage' => 'Business mileage',
                'Policies.0.PolicyUsages.0.DriverUsageFrequency' => 'How often the driver uses the car',
                'Vehicles.0.Owner' => 'Registered owner',
                'Vehicles.0.Keeper' => 'Registered keeper',
                'Vehicles.0.VehicleKeptNight' => 'Where the car is kept overnight',
                'Drivers.0.MedicalOnLicence' => 'Medical condition on the licence',
                'Drivers.0.NonRTAConvictions' => 'Non-motoring convictions',
                'Drivers.0.EverBeenRefusedInsurance' => 'Insurance refused',
                'Drivers.0.Person.Smoker' => 'Smoker',
                'Drivers.0.Person.AnyChildrenUnder16' => 'Children under 16',
            ] as $path => $label) {
                if ($this->valueAt($request, $path) === '') {
                    $missing[] = $label;
                }
            }

            if ($this->valueAt($request, 'Policyholder.ResidentsSinceBirth') === 'N' && $this->valueAt($request, 'Policyholder.ResidentDate') === '') {
                $missing[] = 'Date of UK residency';
            }
        }

        return $missing;
    }

    /**
     * @param  array<string, mixed>  $answers
     * @return list<string>
     */
    private function unplaced(array $answers): array
    {
        $unplaced = [];

        foreach (['fuel', 'transmission', 'body', 'engine_size', 'make', 'model', 'industry', 'doors', 'colour', 'vehicle_class', 'sporting_profession', 'sporting_profession_other', 'team_club'] as $field) {
            if ($this->text($answers[$field] ?? null) !== '') {
                $unplaced[] = $field;
            }
        }

        return $unplaced;
    }

    private function disclosure(mixed $profession): ?string
    {
        $text = $this->text($profession);

        if ($text === '' || in_array(strtolower($text), ['no', 'none', 'n'], true)) {
            return null;
        }

        return 'Sporting profession is stored on the quotation. NVT has no documented Private Car field for it, so it is not sent. The ordinary occupation is unchanged. This result is not a customer-ready offer until that disclosure is agreed.';
    }

    private function configured(string $key): string
    {
        $value = config($key);

        return is_string($value) ? trim($value) : '';
    }

    private function taxiSource(string $source): bool
    {
        return in_array(strtoupper($source), ['FQT', 'SQT', 'SQC'], true);
    }

    /**
     * @param  array<string, mixed>  $target
     */
    private function put(array &$target, string $key, mixed $value): void
    {
        $text = $this->text($value);

        if ($text !== '') {
            $target[$key] = $text;
        }
    }

    private function enumerationMissingIsAcceptable(string $path): bool
    {
        if (strcasecmp($this->configured('integrations.providers.nvt.private_car.product_code'), 'MV') !== 0) {
            return $path === 'Drivers.0.Person.MainEmploymentCategory';
        }

        $lists = app(PrivateCarNvtLists::class);
        $type = match ($path) {
            'Drivers.0.Person.MainOccupation' => 'MainOccupation',
            'Drivers.0.Person.MainEmployment' => 'MainEmployment',
            'Drivers.0.Person.MainEmploymentCategory' => 'MainEmploymentCategory',
            default => null,
        };

        return $type !== null && ! $lists->available($type);
    }

    private function code(mixed $value): string
    {
        $text = $this->text($value);

        return in_array(strtoupper($text), ['TX', 'FQT', 'SQT', 'SQC'], true) ? '' : $text;
    }

    private function text(mixed $value): string
    {
        if (! is_scalar($value) || is_bool($value)) {
            return '';
        }

        return trim((string) $value);
    }

    private function date(mixed $value): string
    {
        $text = $this->text($value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1 ? $text : '';
    }

    private function registration(mixed $value): string
    {
        return strtoupper(str_replace(' ', '', $this->text($value)));
    }

    private function seats(mixed $value): string
    {
        $text = $this->text($value);

        return preg_match('/^\d+$/', $text) === 1 ? $text : '';
    }

    private function flag(mixed $value): string
    {
        return match (strtolower($this->text($value))) {
            'yes', 'y' => 'Y',
            'no', 'n' => 'N',
            default => '',
        };
    }

    private function affirmative(mixed $value): bool
    {
        return in_array(strtolower($this->text($value)), ['y', 'yes'], true);
    }

    /**
     * @param  array<string, mixed>  $request
     */
    private function valueAt(array $request, string $path): string
    {
        $value = $request;

        foreach (explode('.', $path) as $part) {
            if (! is_array($value) || ! array_key_exists($part, $value)) {
                return '';
            }

            $value = $value[$part];
        }

        return $this->text($value);
    }
}
