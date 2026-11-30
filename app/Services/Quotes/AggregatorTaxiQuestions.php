<?php

namespace App\Services\Quotes;

/**
 * Taxi questions taken from the aggregator form. Answers that match the agent
 * taxi quotation are stored on that quotation. The rest stay with the aggregator record.
 */
class AggregatorTaxiQuestions
{
    /**
     * @return list<array{key: string, label: string, fields: list<array<string, mixed>>}>
     */
    public function sections(): array
    {
        return [
            ['key' => 'source', 'label' => 'Aggregator', 'fields' => [
                $this->select('aggregator', 'Which aggregator', ['Compare the Market' => 'Compare the Market', 'GoCompare' => 'GoCompare', 'Confused.com' => 'Confused.com', 'MoneySuperMarket' => 'MoneySuperMarket'], 'source'),
                $this->text('aggregator_reference', 'Aggregator reference', 'source', ['required', 'string', 'max:40']),
                $this->date('quoted_on', 'Date the quote came in', 'source'),
            ]],
            ['key' => 'vehicle', 'label' => 'About the taxi', 'fields' => [
                $this->text('registration', 'Registration number', 'vehicle', ['required', 'string', 'max:20']),
                $this->text('estimated_value', 'Current value of the taxi (£)', 'vehicle', ['required', 'numeric', 'min:1', 'max:150000']),
                $this->select('alarm', 'Alarm or immobiliser', $this->alarms(), 'aggregator'),
                $this->yesNo('tracking', 'Working tracking device?', 'aggregator'),
                $this->yesNo('imported', 'Has the taxi been imported?', 'vehicle'),
                $this->yesNo('cctv', 'Working interior camera or CCTV?', 'aggregator'),
                $this->yesNo('dash_cam', 'Working dash cam?', 'aggregator'),
                $this->yesNo('radio', 'Working two-way radio?', 'aggregator'),
                $this->yesNo('meter', 'Working meter fitted?', 'aggregator'),
                $this->yesNo('modifications', 'Modifications, other than cameras, radios, meters and glass partitions?', 'aggregator'),
                $this->text('modification_details', 'Your modifications', 'aggregator', ['nullable', 'string', 'max:500']),
                $this->text('make', 'Manufacturer', 'vehicle', ['required', 'string', 'max:80']),
                $this->text('model', 'Model', 'vehicle', ['required', 'string', 'max:80']),
                $this->text('year', 'Year of registration', 'vehicle', ['required', 'integer', 'min:1980', 'max:2100']),
                $this->text('seats', 'Seats', 'vehicle', ['required', 'integer', 'min:1', 'max:9']),
                $this->text('engine_size', 'Engine size (cc)', 'vehicle', ['required', 'integer', 'min:1', 'max:20000']),
                $this->text('fuel', 'Fuel', 'vehicle', ['required', 'string', 'max:40']),
                $this->select('transmission', 'Manual or automatic', ['Manual' => 'Manual', 'Automatic' => 'Automatic only'], 'vehicle'),
                $this->yesNo('right_hand_drive', 'UK right-hand drive?', 'vehicle'),
            ]],
            ['key' => 'use', 'label' => 'Owning and using the vehicle', 'fields' => [
                $this->select('purchase_month', 'Month the taxi was bought', $this->months(), 'aggregator'),
                $this->select('purchase_year', 'Year the taxi was bought', $this->years(), 'aggregator'),
                $this->select('usage', 'What will you use the taxi for?', ['Private hire' => 'Private hire', 'Public hire' => 'Public hire'], 'cover'),
                $this->text('business_mileage', 'Miles a year while in use as a taxi', 'cover', ['required', 'integer', 'min:0', 'max:200000']),
                $this->text('private_mileage', 'Miles a year in personal use', 'cover', ['required', 'integer', 'min:0', 'max:200000']),
                $this->select('kept_at_home', 'Kept overnight at home or elsewhere?', ['At home' => 'At home', 'Elsewhere' => 'Elsewhere'], 'aggregator'),
                $this->text('overnight_house', 'Overnight house number or name', 'aggregator', ['nullable', 'string', 'max:80']),
                $this->text('overnight_postcode', 'Overnight address postcode', 'aggregator', ['nullable', 'string', 'max:12']),
                $this->select('kept_overnight', 'Where is the taxi kept at night?', ['Driveway' => 'Parked on drive', 'Garage' => 'Locked garage', 'Street' => 'Street (near home)'], 'cover'),
                $this->yesNo('london_black_cab', 'London black cab?', 'aggregator'),
                $this->yesNo('contract_work', 'Used for contract work?', 'aggregator'),
                $this->text('licensed_passengers', 'Passengers licensed to carry', 'aggregator', ['required', 'integer', 'min:1', 'max:9']),
                $this->yesNo('cash_payments', 'Cash payments taken in the taxi?', 'aggregator'),
                $this->text('licensing_authority', 'Licensing authority', 'cover', ['required', 'string', 'max:120']),
                $this->select('keeper', 'Registered keeper', ['Proposer' => 'Policyholder', 'Spouse or partner' => 'Spouse or partner', 'Employer' => 'Employer', 'Leasing company' => 'Leasing company', 'Another party' => 'Another party'], 'cover'),
            ]],
            ['key' => 'about', 'label' => 'About you', 'fields' => [
                $this->select('title', 'Title', ['Mr' => 'Mr', 'Mrs' => 'Mrs', 'Ms' => 'Ms', 'Miss' => 'Miss'], 'about'),
                $this->select('gender', 'Gender', ['Male' => 'Male', 'Female' => 'Female'], 'about'),
                $this->text('first_name', 'First name', 'about', ['required', 'string', 'max:80']),
                $this->text('last_name', 'Last name', 'about', ['required', 'string', 'max:80']),
                $this->date('date_of_birth', 'Date of birth', 'about'),
                $this->select('marital_status', 'Relationship status', ['Married' => 'Married', 'Single' => 'Single', 'Divorced' => 'Divorced', 'Widowed' => 'Widowed'], 'about'),
                $this->yesNo('home_owner', 'Do you own your home?', 'aggregator'),
                $this->text('address_line_1', 'House number and street', 'about', ['required', 'string', 'max:150']),
                $this->text('city', 'Town or city', 'about', ['required', 'string', 'max:80']),
                $this->text('postcode', 'Postcode', 'about', ['required', 'string', 'max:12']),
                $this->select('occupation', 'Employment', ['Taxi driver' => 'Employed taxi driver', 'Private hire driver' => 'Self employed private hire driver'], 'about'),
                $this->yesNo('other_employment', 'Any other employment?', 'aggregator'),
                $this->select('resident_since_birth', 'Lived in the UK since birth?', ['yes' => 'Since birth', 'no' => 'No'], 'about'),
            ]],
            ['key' => 'licence', 'label' => 'Driving history', 'fields' => [
                $this->select('licence_type', 'Licence held', ['Full UK' => 'Full UK car licence', 'EU' => 'Full EU licence', 'Provisional' => 'Other'], 'licence'),
                $this->text('licence_number', 'Driving licence number', 'licence', ['nullable', 'string', 'max:20']),
                $this->yesNo('qualifications', 'Any driving qualifications?', 'licence'),
                $this->date('licence_date', 'Date this licence was obtained', 'licence'),
                $this->select('badge_month', 'Taxi badge month', $this->months(), 'aggregator'),
                $this->select('badge_year', 'Taxi badge year', $this->years(), 'aggregator'),
                $this->yesNo('ride_share', 'Driver for a ride sharing app?', 'aggregator'),
                $this->yesNo('insurance_refused', 'Policy declined, cancelled, voided or special terms?', 'history'),
                $this->yesNo('medical_conditions', 'Medical conditions the DVLA needs to know about?', 'history'),
            ]],
            ['key' => 'history', 'label' => 'Claims, convictions and cover', 'fields' => [
                $this->yesNo('accidents', 'Any motoring accidents?', 'history'),
                $this->yesNo('claims', 'Motor accidents, claims or losses in the past 5 years?', 'history'),
                $this->yesNo('insurance_cancelled', 'Has insurance ever been cancelled?', 'history'),
                $this->text('claim_details', 'Claim details', 'aggregator', ['nullable', 'string', 'max:500']),
                $this->yesNo('convictions', 'Driving convictions in the past 5 years?', 'history'),
                $this->text('conviction_details', 'Conviction details', 'aggregator', ['nullable', 'string', 'max:500']),
                $this->yesNo('criminal_convictions', 'Unspent non-motoring convictions?', 'aggregator'),
                $this->yesNo('additional_drivers', 'Add another driver?', 'aggregator'),
                $this->select('cover_required', 'Cover', ['Comprehensive' => 'Comprehensive', 'Third party, fire and theft' => 'Third party, fire and theft', 'Third party only' => 'Third party only'], 'cover'),
                $this->select('voluntary_excess', 'Maximum voluntary excess', ['0' => '£0', '250' => '£250', '500' => '£500'], 'cover'),
                $this->select('ncb_years', 'Years of no claims discount', array_combine(array_map('strval', range(0, 9)), array_map(fn (int $year): string => $year === 0 ? 'No NCD' : $year.' years', range(0, 9))), 'cover'),
                $this->select('ncb_earned_on', 'How the no claims discount was earned', ['Taxi' => 'Private hire or public hire', 'Private car' => 'Private car'], 'cover'),
                $this->yesNo('ncb_protected', 'Protect the no claims discount?', 'cover'),
                $this->date('inception_date', 'Cover start date', 'cover'),
                $this->text('phone', 'Telephone', 'about', ['required', 'string', 'max:30']),
                $this->text('email', 'Email', 'about', ['required', 'email', 'max:150']),
                $this->yesNo('contact_consent', 'Happy for the two lowest providers to call?', 'aggregator'),
            ]],
        ];
    }

    public function reference(): string
    {
        return 'CTM-'.strtoupper(bin2hex(random_bytes(3)));
    }

    /**
     * @return array<string, string>
     */
    public function defaults(): array
    {
        return [
            'aggregator' => 'Compare the Market',
            'aggregator_reference' => $this->reference(),
            'quoted_on' => now()->toDateString(),
            'registration' => 'LX17TXI',
            'estimated_value' => '8500',
            'alarm' => 'Factory fitted',
            'tracking' => 'no',
            'imported' => 'no',
            'cctv' => 'yes',
            'dash_cam' => 'yes',
            'radio' => 'no',
            'meter' => 'yes',
            'modifications' => 'no',
            'make' => 'LEV C',
            'model' => 'TX4',
            'year' => '2017',
            'seats' => '5',
            'engine_size' => '2500',
            'fuel' => 'Diesel',
            'transmission' => 'Manual',
            'right_hand_drive' => 'yes',
            'purchase_month' => '05',
            'purchase_year' => '2022',
            'usage' => 'Public hire',
            'business_mileage' => '25000',
            'private_mileage' => '3000',
            'kept_at_home' => 'At home',
            'overnight_house' => '25',
            'overnight_postcode' => 'TQ4 6HA',
            'kept_overnight' => 'Driveway',
            'london_black_cab' => 'no',
            'contract_work' => 'no',
            'licensed_passengers' => '4',
            'cash_payments' => 'yes',
            'licensing_authority' => 'Torbay',
            'keeper' => 'Proposer',
            'title' => 'Mr',
            'gender' => 'Male',
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'date_of_birth' => '1989-05-09',
            'marital_status' => 'Single',
            'home_owner' => 'yes',
            'address_line_1' => '25 St Andrews Road',
            'city' => 'Paignton',
            'postcode' => 'TQ4 6HA',
            'occupation' => 'Taxi driver',
            'other_employment' => 'no',
            'resident_since_birth' => 'yes',
            'licence_type' => 'Full UK',
            'qualifications' => 'no',
            'licence_date' => '2007-06-01',
            'badge_month' => '04',
            'badge_year' => '2016',
            'ride_share' => 'no',
            'insurance_refused' => 'no',
            'medical_conditions' => 'no',
            'accidents' => 'no',
            'claims' => 'no',
            'insurance_cancelled' => 'no',
            'convictions' => 'no',
            'criminal_convictions' => 'no',
            'additional_drivers' => 'no',
            'cover_required' => 'Comprehensive',
            'voluntary_excess' => '250',
            'ncb_years' => '5',
            'ncb_earned_on' => 'Taxi',
            'ncb_protected' => 'no',
            'inception_date' => now()->addWeek()->toDateString(),
            'phone' => '07700900123',
            'email' => 'joe.drein@example.com',
            'contact_consent' => 'yes',
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        $rules = [];

        foreach ($this->sections() as $section) {
            foreach ($section['fields'] as $field) {
                $rules['answers.'.$field['name']] = $field['rules'];
            }
        }

        return $rules;
    }

    /**
     * @param  array<string, string>  $options
     * @param  list<string>  $rules
     * @return array<string, mixed>
     */
    private function select(string $name, string $label, array $options, string $store, array $rules = ['required', 'string', 'max:80']): array
    {
        return ['name' => $name, 'label' => $label, 'type' => 'select', 'options' => $options, 'store' => $store, 'rules' => $rules];
    }

    /**
     * @param  list<string>  $rules
     * @return array<string, mixed>
     */
    private function text(string $name, string $label, string $store, array $rules): array
    {
        return ['name' => $name, 'label' => $label, 'type' => 'text', 'store' => $store, 'rules' => $rules];
    }

    /**
     * @return array<string, mixed>
     */
    private function date(string $name, string $label, string $store): array
    {
        return ['name' => $name, 'label' => $label, 'type' => 'date', 'store' => $store, 'rules' => ['required', 'date']];
    }

    /**
     * @return array<string, mixed>
     */
    private function yesNo(string $name, string $label, string $store): array
    {
        return $this->select($name, $label, ['yes' => 'Yes', 'no' => 'No'], $store, ['required', 'in:yes,no']);
    }

    /**
     * @return array<string, string>
     */
    private function alarms(): array
    {
        return [
            'Factory fitted' => 'Factory fitted',
            'No security device' => 'No security device',
            'Thatcham category 1' => 'Thatcham category 1',
            'Thatcham category 2' => 'Thatcham category 2',
            'Other' => 'Other alarm or immobiliser',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function months(): array
    {
        $months = ['not_bought' => 'Not bought yet'];

        foreach ([
            '01' => 'January', '02' => 'February', '03' => 'March', '04' => 'April',
            '05' => 'May', '06' => 'June', '07' => 'July', '08' => 'August',
            '09' => 'September', '10' => 'October', '11' => 'November', '12' => 'December',
        ] as $value => $label) {
            $months[$value] = $label;
        }

        return $months;
    }

    /**
     * @return array<string, string>
     */
    private function years(): array
    {
        $years = ['not_bought' => 'Not bought yet'];

        for ($year = (int) now()->year; $year >= 1926; $year--) {
            $years[(string) $year] = (string) $year;
        }

        return $years;
    }
}
