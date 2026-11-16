<?php

namespace App\Services\Motor;

use App\Models\Brand;

/**
 * Online Private Car questions for a broker whose workflow is online.
 * The field rules come from the shared catalogue. Rating is not part of this definition.
 */
class PrivateCarPublicDefinition
{
    public function __construct(
        private MotorRiskCatalogue $catalogue,
        private PrivateCarProvider $providers,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function definition(Brand $brand): array
    {
        $nvt = $this->providers->questions($brand) === 'nvt';

        return [
            'name' => 'Private Car Insurance',
            'description' => 'Answer the questions online. An insurer price is not available until a rating connection is authorised.',
            'icon' => 'policy',
            'enabled' => true,
            'outcome' => 'enquire',
            'notice' => $brand->name.' saves this enquiry. No premium is calculated on this page and cover is not issued online.',
            'steps' => [
                'vehicle' => [
                    'label' => 'Vehicle',
                    'intro' => 'Tell us about the car. Search the registration, then confirm the vehicle.',
                    'fields' => $this->grouped($this->fields([
                        'registration', 'vehicle_entry', 'vehicle_details_source', 'vehicle_lookup_snapshot',
                        'make', 'model', 'year', 'fuel', 'engine_size', 'seats', 'vehicle_value',
                        'usage', ...($nvt ? ['driver_usage_frequency'] : []), 'commuting', 'personal_business', 'employer_business', 'another_business', 'carriage_of_goods', 'extended_use', 'permitted_drivers',
                        'owner', 'keeper', 'daytime_parking', 'ionad_day_location', 'overnight_parking', 'ionad_night_location', 'vehicle_kept_at_address', 'overnight_postcode',
                        'has_security', 'alarm_fitted', 'alarm_make', 'immobiliser_fitted', 'immobiliser_make', 'tracker_fitted', 'tracker_make', 'transmission', 'annual_mileage',
                        'private_mileage', 'business_mileage', 'vehicle_modified', 'modification_details',
                    ], ['registration', 'make', 'model']), [
                        'Vehicle' => ['registration', 'make', 'model', 'year', 'fuel', 'engine_size', 'seats', 'vehicle_value', 'transmission'],
                        'How the car is used' => ['usage', 'commuting', 'personal_business', 'employer_business', 'another_business', 'carriage_of_goods', 'extended_use', 'permitted_drivers', 'driver_usage_frequency'],
                        'Ownership and keeping' => ['owner', 'keeper', 'daytime_parking', 'ionad_day_location', 'overnight_parking', 'ionad_night_location', 'vehicle_kept_at_address', 'overnight_postcode'],
                        'Mileage' => ['annual_mileage', 'private_mileage', 'business_mileage'],
                        'Security and modifications' => ['has_security', 'alarm_fitted', 'alarm_make', 'immobiliser_fitted', 'immobiliser_make', 'tracker_fitted', 'tracker_make', 'vehicle_modified', 'modification_details'],
                    ]),
                ],
                'about' => [
                    'label' => 'About you',
                    'intro' => 'We use this to save the quotation against the right person.',
                    'creates_customer' => true,
                    'fields' => $this->grouped([
                        $this->one('title'),
                        ['name' => 'first_name', 'label' => 'First name', 'type' => 'text', 'rules' => ['required', 'string', 'max:80']],
                        ['name' => 'last_name', 'label' => 'Surname', 'type' => 'text', 'rules' => ['required', 'string', 'max:80']],
                        ['name' => 'date_of_birth', 'label' => 'Date of birth', 'type' => 'date', 'rules' => ['required', 'date', 'before:today']],
                        $this->one('gender'),
                        $this->one('marital_status'),
                        ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'rules' => ['required', 'email', 'max:150']],
                        ['name' => 'phone', 'label' => 'Telephone', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:30']],
                        ['name' => 'postcode', 'label' => 'Postcode', 'type' => 'text', 'address_lookup' => true, 'rules' => ['required', 'string', 'max:12']],
                        ...($nvt ? [$this->one('house_number')] : []),
                        ['name' => 'address_line_1', 'label' => 'Address line 1', 'type' => 'text', 'manual_address' => true, 'rules' => ['required', 'string', 'max:120']],
                        ['name' => 'address_line_2', 'label' => 'Address line 2', 'type' => 'text', 'manual_address' => true, 'rules' => ['nullable', 'string', 'max:120']],
                        ['name' => 'city', 'label' => 'Town or city', 'type' => 'text', 'manual_address' => true, 'rules' => ['required', 'string', 'max:80']],
                        $this->one('employment_status'),
                        $this->one('occupation'),
                        ...($nvt ? [$this->employerBusiness($this->one('employers_business'))] : [
                            $this->employerBusiness($this->one('employer_business_type')),
                            $this->employerBusiness($this->one('occupation_full_time')),
                        ]),
                        $this->one('uk_resident_since_birth'),
                        $this->one('uk_resident_since'),
                        ...($nvt ? [
                            $this->one('homeowner'),
                            $this->one('smoker'),
                            $this->one('children_under_16'),
                        ] : []),
                    ], [
                        'Personal information' => ['title', 'first_name', 'last_name', 'date_of_birth', 'gender', 'marital_status', 'email', 'phone'],
                        'Residential address' => ['postcode', 'house_number', 'address_line_1', 'address_line_2', 'city'],
                        'Employment' => ['employment_status', 'occupation', 'employers_business', 'employer_business_type', 'occupation_full_time'],
                        'Other personal circumstances' => ['uk_resident_since_birth', 'uk_resident_since', 'homeowner', 'smoker', 'children_under_16'],
                    ]),
                ],
                'driving' => [
                    'label' => 'Licence and drivers',
                    'intro' => 'Tell us about the driving licence, no-claims bonus, and any claims or convictions.',
                    'fields' => $this->grouped($this->withAdditionalDriver($this->fields([
                        'licence_type', 'licence_date', 'licence_country', 'licence_number',
                        'ncb_years', 'ncb_protected', 'ncb_country', 'ncb_type',
                        'convictions', 'conviction_details', 'conviction_date',
                        'claims', 'claim_details', 'claim_date', 'claim_value',
                        ...($nvt ? ['non_rta_convictions'] : []),
                        'medical_condition', 'medical_details',
                        'additional_driver_date_of_birth',
                    ], ['licence_type'])), [
                        'Driving licence' => ['licence_type', 'licence_date', 'licence_country', 'licence_number'],
                        'No claims bonus' => ['ncb_years', 'ncb_protected', 'ncb_country', 'ncb_type'],
                        'Claims and convictions' => ['convictions', 'conviction_details', 'conviction_date', 'claims', 'claim_details', 'claim_date', 'claim_value', 'non_rta_convictions'],
                        'Medical information' => ['medical_condition', 'medical_details'],
                        'Additional drivers' => ['additional_driver_choice', 'additional_driver_first_name', 'additional_driver_surname', 'additional_driver_date_of_birth'],
                    ]),
                ],
                'cover' => [
                    'label' => 'Cover',
                    'intro' => 'Choose the cover you want. The price is not calculated on this page.',
                    'fields' => $this->fields([
                        'cover_type', 'voluntary_excess', 'household_vehicles', 'uses_other_vehicles', 'other_vehicle_type', 'previous_insurer', 'ever_insured', 'inception_date',
                        'insurance_refused', 'insurance_cancelled', 'insurer_declined_or_special_terms', 'disclosures',
                    ], ['cover_type', 'inception_date']),
                ],
                'result' => [
                    'label' => 'Review',
                    'fields' => [],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function one(string $name): array
    {
        foreach ($this->catalogue->fields('private_car') as $field) {
            if ($field['name'] === $name) {
                return $field;
            }
        }

        return ['name' => $name, 'label' => $name, 'type' => 'text', 'rules' => ['nullable', 'string', 'max:120']];
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    private function withAdditionalDriver(array $fields): array
    {
        $choice = [
            'name' => 'additional_driver_choice',
            'label' => 'Do you want to add an additional driver?',
            'type' => 'choice',
            'options' => ['yes' => 'Yes', 'no' => 'No'],
            'rules' => ['nullable', 'in:yes,no'],
            'help' => '',
        ];
        $names = [
            [
                'name' => 'additional_driver_first_name',
                'label' => 'Additional driver first name',
                'type' => 'text',
                'rules' => ['nullable', 'string', 'max:40'],
                'show_when' => ['field' => 'additional_driver_choice', 'value' => 'yes'],
                'help' => '',
            ],
            [
                'name' => 'additional_driver_surname',
                'label' => 'Additional driver surname',
                'type' => 'text',
                'rules' => ['nullable', 'string', 'max:40'],
                'show_when' => ['field' => 'additional_driver_choice', 'value' => 'yes'],
                'help' => '',
            ],
        ];

        foreach ($fields as $index => $field) {
            if (($field['name'] ?? '') === 'additional_driver_date_of_birth') {
                $fields[$index]['show_when'] = ['field' => 'additional_driver_choice', 'value' => 'yes'];
                array_splice($fields, $index, 0, [$choice, ...$names]);

                return $fields;
            }
        }

        return [$choice, ...$names, ...$fields];
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $required
     * @return list<array<string, mixed>>
     */
    private function fields(array $names, array $required): array
    {
        $byName = [];

        foreach ($this->catalogue->fields('private_car') as $field) {
            $byName[$field['name']] = $field;
        }

        $fields = [];

        foreach ($names as $name) {
            $field = $byName[$name];

            if (in_array($name, $required, true)) {
                $field['rules'] = array_values(array_filter(
                    $field['rules'],
                    fn (string $rule): bool => $rule !== 'nullable',
                ));
                array_unshift($field['rules'], 'required');
            }

            $help = (string) ($field['help'] ?? '');

            if ($help !== '' && preg_match('/Open GI|xsd|UQR|not sent|Motor document/i', $help) === 1) {
                $field['help'] = 'Saved with your enquiry. A live price is not calculated from this answer yet.';
            }

            $fields[] = $this->customerCopy($field);
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private function employerBusiness(array $field): array
    {
        $field['show_when_fields'] = ['employment_status'];
        $field['show_when_values'] = ['E', 'T', 'D', 'S', 'C', 'K', 'L', 'V', 'M', 'Q', 'employed', 'self_employed'];
        $field['required_when_shown'] = true;

        return $field;
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, list<string>>  $groups
     * @return list<array<string, mixed>>
     */
    private function grouped(array $fields, array $groups): array
    {
        foreach ($fields as $index => $field) {
            if (! is_array($field)) {
                continue;
            }

            foreach ($groups as $title => $names) {
                if (in_array($field['name'] ?? '', $names, true)) {
                    $field['group'] = $title;
                }
            }

            $fields[$index] = $this->customerCopy($field);
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private function customerCopy(array $field): array
    {
        $copy = [
            'occupation' => 'What is your current job?',
            'employers_business' => 'What type of business does your employer operate?',
            'employment_status' => 'What is your employment status?',
            'licence_date' => 'Enter the date as DD/MM/YYYY.',
            'annual_mileage' => 'Whole miles for the year.',
            'private_mileage' => 'Miles that are not for business.',
            'business_mileage' => 'Miles for business use.',
            'house_number' => 'The house number or building name.',
            'uk_resident_since_birth' => '',
        ];
        $name = (string) ($field['name'] ?? '');

        if ($name === 'uk_resident_since') {
            $field['label'] = 'When did you start living in the UK?';
            $field['help'] = 'Enter the date as DD/MM/YYYY.';
        }

        if ($name === 'house_number') {
            $field['label'] = 'House number or building name';
        }

        if (array_key_exists($name, $copy)) {
            $field['help'] = $copy[$name];
        }

        if (in_array($name, ['uk_resident_since_birth', 'homeowner', 'smoker', 'children_under_16', 'non_rta_convictions', 'vehicle_modified', 'medical_condition', 'convictions', 'claims'], true)) {
            $options = $field['options'] ?? [];

            if (is_array($options) && isset($options['yes'], $options['no'])) {
                $field['type'] = 'choice';
                $field['options'] = ['yes' => 'Yes', 'no' => 'No'];
            }
        }

        return $field;
    }
}
