<?php

namespace App\Services\Motor;

/**
 * Shared motor risk fields, with a separate question set for each product.
 * Taxi keeps its own journey and the NVT product TX. Private Car does not
 * borrow that product code.
 */
class MotorRiskCatalogue
{
    /**
     * @return list<array{name: string, label: string, type: string, rules: list<string>, options?: array<string, string>}>
     */
    public function fields(string $productCode): array
    {
        if ($productCode !== 'private_car') {
            return [];
        }

        $registration = $this->text('registration', 'Registration', 12);
        $registration['lookup'] = true;
        $postcode = $this->text('postcode', 'Postcode', 12);
        $postcode['address_lookup'] = true;
        $line1 = $this->text('address_line_1', 'Address line 1', 120);
        $line1['manual_address'] = true;
        $line2 = $this->text('address_line_2', 'Address line 2', 120);
        $line2['manual_address'] = true;
        $city = $this->text('city', 'Town or city', 80);
        $city['manual_address'] = true;
        $convictionDetails = ['name' => 'conviction_details', 'label' => 'Conviction details', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:2000'], 'show_when' => ['field' => 'convictions', 'value' => 'yes'], 'ogi_list' => 'UQR15', 'xml_path' => 'Person/Conviction/OffenceCode', 'provider_unavailable' => true, 'help' => ''];
        $claimDetails = ['name' => 'claim_details', 'label' => 'Claim details', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:2000'], 'show_when' => ['field' => 'claims', 'value' => 'yes'], 'ogi_list' => 'UQR18', 'xml_path' => 'Person/Incident/ClmType', 'help' => ''];
        $parking = ['driveway' => 'Driveway', 'garage' => 'Garage', 'street' => 'Street', 'car_park' => 'Car park', 'other' => 'Other'];
        $occupation = $this->text('occupation', 'Occupation', 120);
        $occupation['ogi_list'] = 'UQR35';
        $occupation['xml_path'] = 'Person/Occupation/OccType';
        $occupation['provider_unavailable'] = true;
        $occupation['help'] = '';
        $annual = ['name' => 'annual_mileage', 'label' => 'Annual mileage', 'type' => 'number', 'rules' => ['nullable', 'integer', 'min:0', 'max:200000'], 'help' => 'Whole miles. When the car is not used for business, this is the private mileage.'];

        return [
            $registration,
            ['name' => 'vehicle_entry', 'label' => 'Vehicle entry', 'type' => 'hidden', 'rules' => ['nullable', 'in:lookup,manual']],
            ['name' => 'vehicle_details_source', 'label' => 'Vehicle detail source', 'type' => 'hidden', 'rules' => ['nullable', 'in:lookup,corrected,manual']],
            ['name' => 'vehicle_lookup_snapshot', 'label' => 'Vehicle lookup snapshot', 'type' => 'hidden', 'rules' => ['nullable', 'string', 'max:2000']],
            $this->makeField(),
            $this->text('model', 'Model', 80),
            $this->fieldListQuestion('title', 'Title', 'uQRTL', 'Person/Title'),
            $this->fieldListQuestion('gender', 'Gender', 'UQR25', 'Person/Gender'),
            ['name' => 'year', 'label' => 'Year', 'type' => 'number', 'rules' => ['nullable', 'integer', 'min:1950', 'max:'.(now()->year + 1)]],
            ['name' => 'engine_size', 'label' => 'Engine size (cc)', 'type' => 'number', 'rules' => ['nullable', 'integer', 'min:0', 'max:10000']],
            ['name' => 'seats', 'label' => 'Seats', 'type' => 'number', 'rules' => ['nullable', 'integer', 'min:1', 'max:9'], 'xml_path' => 'Vehicle/Seats', 'help' => 'Filled from the registration when that lookup includes a seat count.'],
            $this->coded('fuel', 'Fuel', ['petrol' => 'Petrol', 'diesel' => 'Diesel', 'hybrid' => 'Hybrid', 'electric' => 'Electric', 'other' => 'Other'], 'UQR32', 'Vehicle/FuelType', ''),
            ['name' => 'vehicle_value', 'label' => 'Vehicle value (£)', 'type' => 'text', 'rules' => ['nullable', 'numeric', 'min:0', 'max:10000000']],
            $this->choice('usage', 'Vehicle usage', ['social' => 'Social, domestic and pleasure', 'commuting' => 'Commuting', 'business' => 'Business use', 'other' => 'Other']),
            $this->fieldListQuestion('commuting', 'Is the vehicle used for commuting?', 'UQR19', 'Person/Commuting'),
            $this->fieldListQuestion('personal_business', 'Is the vehicle used for the proposer\'s business?', 'UQR19', 'Person/PersonalBus'),
            $this->fieldListQuestion('employer_business', 'Is the vehicle used for an employer\'s business?', 'UQR19', 'Person/EmpBus'),
            $this->fieldListQuestion('another_business', 'Is the vehicle used for someone else\'s business?', 'UQR19', 'Person/AnothersBus'),
            $this->fieldListQuestion('carriage_of_goods', 'Is the vehicle used to carry goods?', 'UQR19', 'Person/CarriageOfGoods'),
            $this->fieldListQuestion('extended_use', 'Is extended use required?', 'UQR19', 'Person/ExtendedUse'),
            $this->fieldListQuestion('permitted_drivers', 'Who is insured to drive?', 'UQR01', 'Vehicle/PermittedDrivers'),
            $this->coded('owner', 'Who is the registered owner?', [
                'policyholder' => 'Policyholder',
                'spouse' => 'Spouse or partner',
                'employer' => 'Employer',
                'leasing' => 'Leasing company',
                'other' => 'Another party',
            ], 'UQR08', 'Vehicle/Owner', ''),
            $this->coded('keeper', 'Who is the registered keeper?', [
                'policyholder' => 'Policyholder',
                'spouse' => 'Spouse or partner',
                'employer' => 'Employer',
                'leasing' => 'Leasing company',
                'other' => 'Another party',
            ], 'UQR08', 'Vehicle/Keeper', ''),
            $this->draftChoice('daytime_parking', 'Where is the vehicle kept during the day?', $parking, ''),
            $this->coded('overnight_parking', 'Overnight parking', $parking, 'UQR33', 'Vehicle/NightLocation', ''),
            ['name' => 'overnight_postcode', 'label' => 'Overnight postcode', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:12'], 'xml_path' => 'Vehicle/OvernightPostCode', 'show_when' => ['field' => 'vehicle_kept_at_address', 'value' => 'no'], 'required_when_shown' => true, 'help' => 'The postcode where the car is kept overnight.'],
            $this->choice('vehicle_kept_at_address', 'Is the vehicle normally kept at this address overnight?', ['yes' => 'Yes', 'no' => 'No']),
            $this->fieldListQuestion('has_security', 'Does the vehicle have a security device?', 'UQR19', 'Vehicle/HasSecurity'),
            $this->fieldListQuestion('alarm_fitted', 'Who fitted the alarm?', 'UQR37', 'Vehicle/AlarmSecurityFitted') + ['show_when' => ['field' => 'has_security', 'value' => 'yes']],
            $this->fieldListQuestion('immobiliser_fitted', 'Who fitted the immobiliser?', 'UQR37', 'Vehicle/ImmobSecurityFitted') + ['show_when' => ['field' => 'has_security', 'value' => 'yes']],
            $this->fieldListQuestion('tracker_fitted', 'Who fitted the tracker?', 'UQR37', 'Vehicle/TrackerSecurityFitted') + ['show_when' => ['field' => 'has_security', 'value' => 'yes']],
            $this->fieldListQuestion('alarm_make', 'Alarm make', 'UQR94', 'Vehicle/AlarmSecurityMake') + ['show_when' => ['field' => 'has_security', 'value' => 'yes']],
            $this->fieldListQuestion('immobiliser_make', 'Immobiliser make', 'UQR92', 'Vehicle/ImmobSecurityMake') + ['show_when' => ['field' => 'has_security', 'value' => 'yes']],
            $this->fieldListQuestion('tracker_make', 'Tracker make', 'UQR96', 'Vehicle/TrackerSecurityMake') + ['show_when' => ['field' => 'has_security', 'value' => 'yes']],
            $this->fieldListQuestion('transmission', 'Transmission', 'UQR42', 'Vehicle/Transmission'),
            $annual,
            ['name' => 'private_mileage', 'label' => 'Private mileage', 'type' => 'number', 'rules' => ['nullable', 'integer', 'min:0', 'max:200000'], 'xml_path' => 'Person/PrivateMileage', 'show_when_fields' => ['employer_business', 'personal_business', 'another_business', 'carriage_of_goods', 'extended_use'], 'show_when_values' => ['yes', 'Y'], 'required_when_shown' => true, 'help' => 'Whole miles that are not business mileage.'],
            ['name' => 'business_mileage', 'label' => 'Business mileage', 'type' => 'number', 'rules' => ['nullable', 'integer', 'min:0', 'max:200000'], 'xml_path' => 'Person/BusinessMileage', 'show_when_fields' => ['employer_business', 'personal_business', 'another_business', 'carriage_of_goods', 'extended_use'], 'show_when_values' => ['yes', 'Y'], 'required_when_shown' => true, 'help' => 'Whole miles.'],
            $this->yesNo('vehicle_modified', 'Has the vehicle been modified?', 'UQR19', 'Vehicle/Modified', ''),
            ['name' => 'modification_details', 'label' => 'Modification details', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:2000'], 'show_when' => ['field' => 'vehicle_modified', 'value' => 'yes'], 'ogi_list' => 'UQR99', 'xml_path' => 'Vehicle/Modification/Description', 'provider_unavailable' => true, 'help' => ''],
            $occupation,
            $this->text('industry', 'Industry', 120),
            ['open_gi_only' => true, 'required_when_shown' => true, 'help' => 'The business the employer operates. Choose it from the Open GI business-type list.', 'show_when_fields' => ['employment_status'], 'show_when_values' => ['E', 'T', 'D', 'S', 'C', 'K', 'L', 'V', 'M', 'Q', 'employed', 'self_employed']] + $this->fieldListQuestion('employer_business_type', 'Employer\'s business', 'UQR38', 'Person/Occupation/BusType'),
            ['open_gi_only' => true, 'required_when_shown' => true, 'help' => 'Whether the occupation is full time. The answer is taken from the Open GI full-time list.', 'show_when_fields' => ['employment_status'], 'show_when_values' => ['E', 'T', 'D', 'S', 'C', 'K', 'L', 'V', 'M', 'Q', 'employed', 'self_employed']] + $this->fieldListQuestion('occupation_full_time', 'Is this occupation full time?', 'UQR19', 'Person/Occupation/FullPart'),
            $this->coded('employment_status', 'Employment status', [
                'employed' => 'Employed',
                'self_employed' => 'Self-employed',
                'retired' => 'Retired',
                'student' => 'Student',
                'unemployed' => 'Unemployed',
                'homemaker' => 'Homemaker',
                'other' => 'Other',
            ], 'UQR07', 'Person/Occupation/EmpStat', ''),
            $this->coded('marital_status', 'Marital status', [
                'married' => 'Married',
                'single' => 'Single',
                'divorced' => 'Divorced',
                'widowed' => 'Widowed',
                'separated' => 'Separated',
                'civil_partnership' => 'Civil partnership',
                'cohabiting' => 'Living with partner',
                'other' => 'Other',
            ], 'UQR17', 'Person/MaritalStatus', ''),
            ['name' => 'employers_business', 'label' => "Employer's business", 'type' => 'select', 'rules' => ['nullable', 'string', 'max:40'], 'options' => [], 'nvt_only' => true, 'help' => ''],
            ['name' => 'homeowner', 'label' => 'Homeowner', 'type' => 'select', 'rules' => ['nullable', 'string', 'max:40'], 'options' => [], 'nvt_only' => true, 'help' => ''],
            ['name' => 'driver_usage_frequency', 'label' => 'How often the driver uses the car', 'type' => 'select', 'rules' => ['nullable', 'string', 'max:40'], 'options' => [], 'nvt_only' => true, 'help' => ''],
            ['name' => 'house_number', 'label' => 'House number', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:20'], 'nvt_only' => true, 'help' => ''],
            ['name' => 'residents_since_birth', 'label' => 'Resident in the UK since birth', 'type' => 'select', 'rules' => ['nullable', 'in:yes,no'], 'options' => ['yes' => 'Yes', 'no' => 'No'], 'nvt_only' => true, 'help' => ''],
            ['name' => 'resident_date', 'label' => 'UK resident since', 'type' => 'date', 'rules' => ['nullable', 'date'], 'show_when' => ['field' => 'residents_since_birth', 'value' => 'no'], 'nvt_only' => true, 'help' => ''],
            ['name' => 'smoker', 'label' => 'Smoker', 'type' => 'select', 'rules' => ['nullable', 'in:yes,no'], 'options' => ['yes' => 'Yes', 'no' => 'No'], 'nvt_only' => true, 'help' => ''],
            ['name' => 'children_under_16', 'label' => 'Children under 16', 'type' => 'select', 'rules' => ['nullable', 'in:yes,no'], 'options' => ['yes' => 'Yes', 'no' => 'No'], 'nvt_only' => true, 'help' => ''],
            ['name' => 'non_rta_convictions', 'label' => 'Non-motoring convictions', 'type' => 'select', 'rules' => ['nullable', 'in:yes,no'], 'options' => ['yes' => 'Yes', 'no' => 'No'], 'nvt_only' => true, 'help' => ''],
            [
                'name' => 'sporting_profession',
                'label' => 'Sporting profession',
                'type' => 'select',
                'rules' => ['nullable', 'string', 'max:120'],
                'options' => [
                    'Rugby Player' => 'Rugby Player',
                    'Footballer' => 'Footballer',
                    'Cricketer' => 'Cricketer',
                    'Boxer' => 'Boxer',
                    'Tennis Player' => 'Tennis Player',
                    'Professional Athlete' => 'Professional Athlete',
                    'other' => 'Other',
                ],
                'help' => '',
            ],
            [
                'name' => 'sporting_profession_other',
                'label' => 'Other sporting profession',
                'type' => 'text',
                'rules' => ['nullable', 'string', 'max:120'],
                'show_when' => ['field' => 'sporting_profession', 'value' => 'other'],
                'help' => 'Enter the sporting profession. It is kept on the quotation and is not sent for rating.',
            ],
            $this->text('team_club', 'Team / club', 120),
            ['name' => 'date_of_birth', 'label' => 'Date of birth', 'type' => 'date', 'rules' => ['nullable', 'date', 'before:today'], 'xml_path' => 'Person/DateOfBirth', 'help' => 'The proposer date of birth. A rating request stays closed until this is entered.'],
            $this->coded('licence_type', 'Driving licence', ['full' => 'Full', 'provisional' => 'Provisional', 'other' => 'Other'], 'UQR05', 'Person/LicType', ''),
            ['name' => 'licence_date', 'label' => 'Licence held from', 'type' => 'date', 'rules' => ['nullable', 'date'], 'help' => 'Enter the date as DD/MM/YYYY. The years held are calculated from this date.'],
            $this->choice('uk_resident_since_birth', 'Have you lived in the UK since birth?', ['yes' => 'Yes', 'no' => 'No']),
            ['name' => 'uk_resident_since', 'label' => 'UK resident since', 'type' => 'date', 'rules' => ['nullable', 'date'], 'show_when' => ['field' => 'uk_resident_since_birth', 'value' => 'no'], 'help' => 'The years of UK residency are calculated from this date. An existing duration is kept until this date is entered.'],
            ['name' => 'licence_held', 'label' => 'Licence held for', 'type' => 'number', 'rules' => ['nullable', 'integer', 'min:0', 'max:80'], 'xml_path' => 'Person/LicHeld', 'help' => 'The number of units the licence has been held. The unit is a separate question.'],
            $this->fieldListQuestion('licence_unit', 'Licence duration unit', 'UQR29', 'Person/LicUnit'),
            $this->fieldListQuestion('licence_country', 'Licence country', 'UQR43', 'Person/LicCountry'),
            ['name' => 'residency_period', 'label' => 'UK residency period', 'type' => 'number', 'rules' => ['nullable', 'integer', 'min:0', 'max:120'], 'xml_path' => 'Person/ResPeriod', 'help' => 'Answer this when the proposer was not born in the UK.'],
            $this->fieldListQuestion('residency_unit', 'Residency duration unit', 'UQR29', 'Person/ResUnit'),
            $this->text('licence_number', 'Licence number', 32),
            ['name' => 'ncb_years', 'label' => 'No claims bonus (years)', 'type' => 'number', 'rules' => ['nullable', 'integer', 'min:0', 'max:30']],
            $this->yesNo('ncb_protected', 'Protect the no-claims bonus?', 'UQR19', 'Vehicle/NCBProtected', ''),
            $this->fieldListQuestion('ncb_country', 'No-claims bonus country', 'UQR43', 'Vehicle/NCBCountry'),
            $this->fieldListQuestion('ncb_type', 'No-claims bonus type', 'UQR44', 'Vehicle/NCBType'),
            $this->yesNo('convictions', 'Any driving-related convictions in the past five years?', 'UQR19', 'Person/HasConvictions', ''),
            $convictionDetails,
            ['name' => 'conviction_date', 'label' => 'Conviction date', 'type' => 'date', 'rules' => ['nullable', 'date'], 'show_when' => ['field' => 'convictions', 'value' => 'yes'], 'xml_path' => 'Person/Conviction/ConvictionDate', 'help' => ''],
            $this->yesNo('claims', 'Any accidents, claims or losses in the past five years?', 'UQR19', 'Person/HasAccidents', ''),
            $claimDetails,
            ['name' => 'claim_date', 'label' => 'Claim date', 'type' => 'date', 'rules' => ['nullable', 'date'], 'show_when' => ['field' => 'claims', 'value' => 'yes'], 'xml_path' => 'Person/Incident/ClaimDate', 'help' => ''],
            ['name' => 'claim_value', 'label' => 'Claim value (£)', 'type' => 'text', 'rules' => ['nullable', 'numeric', 'min:0', 'max:10000000'], 'show_when' => ['field' => 'claims', 'value' => 'yes'], 'xml_path' => 'Person/Incident/ClaimValue', 'help' => 'The claim amount.'],
            $this->choice('medical_condition', 'Medical condition to disclose', ['yes' => 'Yes', 'no' => 'No']) + ['provider_unverified' => true, 'help' => ''],
            ['name' => 'medical_details', 'label' => 'Medical details', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:2000'], 'show_when' => ['field' => 'medical_condition', 'value' => 'yes'], 'help' => ''],
            $this->text('additional_driver_name', 'Additional driver name', 80),
            ['name' => 'additional_driver_date_of_birth', 'label' => 'Additional driver date of birth', 'type' => 'date', 'rules' => ['nullable', 'date', 'before:today']],
            $postcode,
            $line1,
            $line2,
            $city,
            $this->coded('cover_type', 'Cover', ['comprehensive' => 'Comprehensive', 'third_party_fire_theft' => 'Third party, fire and theft', 'third_party' => 'Third party only'], 'UQR30', 'Vehicle/CoverType', ''),
            ['name' => 'voluntary_excess', 'label' => 'Voluntary excess (£)', 'type' => 'text', 'rules' => ['nullable', 'numeric', 'min:0', 'max:100000'], 'xml_path' => 'Policy/VolExcess'],
            $this->text('previous_insurer', 'Previous insurer', 120),
            $this->fieldListQuestion('ever_insured', 'Has the proposer been insured before?', 'UQR19', 'Policy/EverInsured'),
            $this->yesNo('insurance_refused', 'Has an insurer refused cover?', 'UQR19', 'Policy/InsRefused', ''),
            $this->yesNo('insurance_cancelled', 'Has an insurer cancelled cover?', 'UQR19', 'Policy/InsCancelled', ''),
            ['name' => 'inception_date', 'label' => 'Policy start date', 'type' => 'date', 'rules' => ['nullable', 'date']],
            ['name' => 'household_vehicles', 'label' => 'Vehicles in the household', 'type' => 'number', 'rules' => ['nullable', 'integer', 'min:1', 'max:20'], 'xml_path' => 'Policy/TotalVehiclesInHousehold', 'help' => 'Include every car kept at the household, including this one. This is not the number of vehicles the proposer owns personally.'],
            $this->choice('uses_other_vehicles', 'Do you use another car or van, including a company car?', ['yes' => 'Yes', 'no' => 'No']) + ['help' => 'This is separate from the number of cars kept at the household. It is not sent to Open GI.'],
            ['name' => 'other_vehicle_type', 'label' => 'What other vehicle do you use?', 'type' => 'select', 'rules' => ['nullable', 'in:1VE,UVE,COVE,CXVE'], 'options' => ['1VE' => 'Own another car or van', 'UVE' => 'Have use of another car', 'COVE' => 'Company car including personal use', 'CXVE' => 'Company car excluding personal use'], 'show_when' => ['field' => 'uses_other_vehicles', 'value' => 'yes'], 'help' => 'Stored for Ionad. It is not sent to Open GI.'],
            $this->choice('insurer_declined_or_special_terms', 'Has an insurer ever refused, cancelled or voided a policy, or imposed special terms?', ['yes' => 'Yes', 'no' => 'No']) + ['help' => 'Answer this separately from the refused and cancelled questions. It is not sent to Open GI.'],
            $this->choice('ionad_day_location', 'Daytime parking place', ['VKD1' => 'At home', 'VKD2' => 'Office or factory car park', 'VKD3' => 'Open public car park', 'VKD4' => 'Secure public car park', 'VKD5' => 'Street away from home']) + ['help' => 'Choose this only when the daytime place matches one of these. A general garage or driveway answer is not copied here. It is not sent to Open GI.'],
            $this->choice('ionad_night_location', 'Overnight parking place', ['4' => 'Drive', '12' => 'Street outside home', '10' => 'Locked garage', '11' => 'Unlocked garage', '13' => 'Street away from home', '7' => 'Locked compound']) + ['help' => 'A general garage answer does not say whether the garage is locked. It is not sent to Open GI.'],
            ['name' => 'disclosures', 'label' => 'Underwriting disclosures', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:4000']],
        ];
    }

    /**
     * Taxi questions stay in the taxi journey. This only records which NVT
     * product that journey is allowed to use.
     */
    public function nvtProduct(string $productCode): ?string
    {
        return match ($productCode) {
            'taxi' => 'TX',
            default => null,
        };
    }

    /**
     * @param  array<string, string>  $options
     * @return array{name: string, label: string, type: string, rules: list<string>, options: array<string, string>}
     */
    private function choice(string $name, string $label, array $options): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'type' => 'select',
            'rules' => ['nullable', 'in:'.implode(',', array_keys($options))],
            'options' => $options,
        ];
    }

    /**
     * @param  array<string, string>  $options
     * @return array<string, mixed>
     */
    private function coded(string $name, string $label, array $options, string $list, string $path, string $help): array
    {
        return [
            ...$this->choice($name, $label, $options),
            'ogi_list' => $list,
            'xml_path' => $path,
            'help' => $help,
            'provider_unverified' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pendingList(string $name, string $label, string $list, string $path, string $help): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'type' => 'select',
            'rules' => ['nullable', 'string', 'max:40'],
            'options' => [],
            'ogi_list' => $list,
            'xml_path' => $path,
            'provider_unavailable' => true,
            'help' => $help,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function yesNo(string $name, string $label, string $list, string $path, string $help): array
    {
        return [
            ...$this->coded($name, $label, ['yes' => 'Yes', 'no' => 'No'], $list, $path, $help),
            'local_yes_no' => true,
        ];
    }

    /**
     * @param  array<string, string>  $options
     * @return array<string, mixed>
     */
    private function draftChoice(string $name, string $label, array $options, string $help): array
    {
        return [
            ...$this->choice($name, $label, $options),
            'help' => $help,
            'provider_unverified' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function makeField(): array
    {
        return [
            ...$this->text('make', 'Make', 80),
            'ogi_list' => 'UQR26',
            'xml_path' => 'Vehicle/Make',
        ];
    }

    /**
     * A question whose options come only from its own field-path lookup.
     *
     * @return array<string, mixed>
     */
    private function fieldListQuestion(string $name, string $label, string $list, string $path): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'type' => 'select',
            'rules' => ['nullable', 'string', 'max:40'],
            'options' => [],
            'ogi_list' => $list,
            'xml_path' => $path,
            'requires_provider_field' => true,
            'help' => '',
        ];
    }

    /**
     * @return array{name: string, label: string, type: string, rules: list<string>}
     */
    private function text(string $name, string $label, int $max): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'type' => 'text',
            'rules' => ['nullable', 'string', 'max:'.$max],
        ];
    }
}
