<?php

namespace App\Services\Ionad;

use App\Models\Quotation;
use App\Services\ActivityRecorder;
use App\Support\MotorCoverType;

/**
 * Builds the read-only Private Car payload read by Ionad Car Autofill v1.1.
 * Dropdown labels are returned only where that extension's option list uses the same wording.
 */
class IonadCarQuote
{
    public function __construct(private ActivityRecorder $activity) {}

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $brandId, string $reference): ?array
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,99}$/', $reference)) {
            return null;
        }

        $quotation = Quotation::query()
            ->where('brand_id', $brandId)
            ->whereRaw('lower(reference) = ?', [strtolower($reference)])
            ->with(['customer', 'product', 'brand', 'latestVersion'])
            ->first();

        if (! $quotation instanceof Quotation || $quotation->product?->code !== 'private_car') {
            return null;
        }

        $payload = $this->payload($quotation);
        $this->activity->record($quotation, 'ionad.quote_retrieved', 'An authorised staff member retrieved this Private Car quotation for Ionad autofill.', $quotation->customer_id, [
            'quote_version' => $payload['quoteVersion'],
            'schema_version' => '1.1',
        ]);

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Quotation $quotation): array
    {
        $version = $quotation->latestVersion;
        $proposal = is_array($version?->proposal_data) ? $version->proposal_data : [];
        $risk = is_array($proposal['motor_risk'] ?? null) ? $proposal['motor_risk'] : [];
        $values = is_array($risk['values'] ?? null) ? $risk['values'] : [];
        $customer = $quotation->customer;
        $manual = $this->review($values, $risk);

        $payload = [
            'success' => true,
            'schemaVersion' => '1.1',
            'quoteReference' => $quotation->reference,
            'quoteVersion' => $version?->version_number,
            'product' => $quotation->product?->name,
            'broker' => $quotation->brand?->name,
            'retrievedAt' => now()->toIso8601String(),
            'vehicle' => array_filter([
                'registration' => $this->text($values, 'registration'),
                'make' => $this->selectionLabel($risk, 'make') ?? $this->text($values, 'make'),
                'model' => $this->selectionLabel($risk, 'model') ?? $this->text($values, 'model'),
                'usage' => $this->usage($values['usage'] ?? null),
                'annualMileage' => $this->integer($values['annual_mileage'] ?? null),
                'dayParking' => $this->dayParking($values),
                'nightParking' => $this->nightParking($values),
                'atHomeOvernight' => $this->yesNo($values['vehicle_kept_at_address'] ?? null),
                'carsAtHousehold' => $this->household($values['household_vehicles'] ?? null),
            ], fn (mixed $value): bool => $value !== null && $value !== ''),
            'proposer' => array_filter([
                'title' => $this->plain($customer?->title),
                'firstName' => $this->plain($customer?->first_name),
                'surname' => $this->plain($customer?->last_name),
                'dateOfBirth' => $customer?->date_of_birth?->toDateString(),
                'employmentStatus' => $this->employment($values['employment_status'] ?? null),
                'occupation' => $this->text($values, 'occupation'),
                'occupationDescription' => $this->selectionLabel($risk, 'occupation'),
                'industry' => $this->industry($values, $risk),
                'usesOtherVehicles' => $this->yesNo($values['uses_other_vehicles'] ?? null),
                'otherVehicleType' => $this->otherVehicle($values['other_vehicle_type'] ?? null),
                'hasAdditionalDrivers' => $this->additionalDriverAnswer($risk),
                'address' => array_filter([
                    'line1' => $this->text($values, 'address_line_1'),
                    'line2' => $this->text($values, 'address_line_2'),
                    'line4' => $this->text($values, 'city'),
                    'postcode' => $this->text($values, 'postcode'),
                ], fn (mixed $value): bool => $value !== null && $value !== ''),
            ], fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []),
            'driving' => array_filter([
                'licenceType' => $this->licence($values['licence_type'] ?? null),
                'ncdYears' => $this->integer($values['ncb_years'] ?? null),
                'licenceHeldFor' => $this->integer($values['licence_held'] ?? null),
            ], fn (mixed $value): bool => $value !== null && $value !== ''),
        ];

        foreach ([
            'proposerHasClaims' => $values['claims'] ?? null,
            'proposerHasConvictions' => $values['convictions'] ?? null,
            'proposerMedicalConditions' => $values['medical_condition'] ?? null,
            'proposerPolicyCancelled' => $values['insurer_declined_or_special_terms'] ?? null,
        ] as $key => $value) {
            $answer = $this->yesNo($value);

            if ($answer !== null) {
                $payload[$key] = $answer;
            }
        }

        if ($manual !== []) {
            $payload['manual'] = $manual;
        }

        $payload['ers'] = $this->ers($quotation, $values, $risk);

        return $payload;
    }

    /**
     * Labels on https://etrade.ers.com/. Only stored answers are included.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $risk
     * @return array{insurer: string, url: string, fields: list<array{section: string, label: string, value: string}>}
     */
    private function ers(Quotation $quotation, array $values, array $risk): array
    {
        $customer = $quotation->customer;
        $fields = [];
        $put = function (string $section, string $label, ?string $value) use (&$fields): void {
            if ($value === null || $value === '') {
                return;
            }

            $fields[] = ['section' => $section, 'label' => $label, 'value' => $value];
        };
        $person = 'About the Policyholder';
        $driver = 'Driver';
        $first = $this->plain($customer?->first_name);
        $surname = $this->plain($customer?->last_name);
        $title = $this->plain($customer?->title);
        $middle = $this->plain($customer?->middle_name);
        $born = $customer?->date_of_birth?->toDateString();
        $gender = $this->gender($values, $risk);

        if ($first !== null && $surname !== null) {
            $put($person, 'Policyholder Type', 'Individual');
            $put($driver, 'Relationship to Proposer', 'Proposer');
        } elseif ($this->plain($customer?->organisation_name) !== null) {
            $put($person, 'Policyholder Type', 'Company');
            $put($person, 'Company / Organisation Name', $this->plain($customer?->organisation_name));
        }

        foreach ([$person, $driver] as $section) {
            $put($section, 'Title', $title);
            $put($section, 'First Name', $first);
            $put($section, 'Middle Name / Initials', $middle);
            $put($section, 'Surname', $surname);
            $put($section, 'Gender', $gender);
            $put($section, 'Date of Birth', $born);
        }

        $put('Address', 'Line 1', $this->text($values, 'address_line_1'));
        $put('Address', 'Line 2', $this->text($values, 'address_line_2'));
        $put('Address', 'Town', $this->text($values, 'city'));
        $put('Address', 'Postcode', $this->upper($this->text($values, 'postcode')));

        $put('Vehicle Details', 'Cover', $this->cover($values['cover_type'] ?? null));
        $put('Vehicle Details', 'Registration Number', $this->upper($this->text($values, 'registration')));
        $put('Vehicle Details', 'Make', $this->selectionLabel($risk, 'make') ?? $this->text($values, 'make'));
        $put('Vehicle Details', 'Model', $this->selectionLabel($risk, 'model') ?? $this->text($values, 'model'));
        $put('Vehicle Details', 'Cubic Capacity', $this->digits($values['engine_size'] ?? null));
        $put('Vehicle Details', 'Fuel', $this->fuel($values, $risk));
        $put('Vehicle Details', 'Transmission', $this->selectionLabel($risk, 'transmission'));
        $put('Vehicle Details', 'Seats', $this->digits($values['seats'] ?? null));
        $put('Vehicle Details', 'Manufactured', $this->digits($values['year'] ?? null));
        $put('Vehicle Details', 'Value', $this->text($values, 'vehicle_value'));

        $put('Usage', 'Use', $this->ersUse($values['usage'] ?? null));
        $put('Usage', 'Annual Mileage', $this->digits($values['annual_mileage'] ?? null));

        if ($this->yesNo($values['vehicle_kept_at_address'] ?? null) === 'Yes') {
            $put('Additional Details', 'Overnight Postcode', $this->upper($this->text($values, 'postcode')));
        }
        $put('Additional Details', 'Overnight Location', $this->overnight($values));
        $put('Additional Details', 'Owner of Vehicle', $this->readable($this->text($values, 'owner')));
        $put('Additional Details', 'Keeper of Vehicle', $this->readable($this->text($values, 'keeper')));
        $put('Additional Details', 'No Claims Bonus Years', $this->digits($values['ncb_years'] ?? null));

        $put($driver, 'Marital Status', $this->marital($values, $risk));
        $put($driver, 'UK Resident since Birth?', $this->yesNo($values['uk_resident_since_birth'] ?? null));

        $put('Driving Licence', 'Type', $this->licence($values['licence_type'] ?? null));
        $put('Driving Licence', 'Date Passed', $this->text($values, 'licence_date'));

        $put('Primary Occupation', 'Employment Type', $this->employment($values['employment_status'] ?? null));
        $put('Primary Occupation', 'Occupation', $this->selectionLabel($risk, 'occupation') ?? $this->readable($this->text($values, 'occupation')));
        $put('Primary Occupation', 'Business', $this->industry($values, $risk));
        $put('Primary Occupation', 'Full Time', $this->yesNo($values['occupation_full_time'] ?? null));

        $put('Other', 'Has any motor insurance been cancelled or voided?', $this->yesNo($values['insurance_cancelled'] ?? null));
        $put('Other', 'Has any motor insurance been refused?', $this->yesNo($values['insurance_refused'] ?? null));

        return [
            'insurer' => 'ERS',
            'url' => 'https://etrade.ers.com/',
            'fields' => $fields,
        ];
    }

    /**
     * Answers that must not be written into an Ionad control.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $risk
     * @return list<array{field: string, source: string, reason: string, status: string}>
     */
    private function review(array $values, array $risk): array
    {
        $rows = [];
        $this->reviewRow($rows, 'Registered owner', $this->text($values, 'owner'), 'UQR08 returned VT values and VT codes, and no ABI codes. Ionad has no verified owner control for those values.');
        $this->reviewRow($rows, 'Registered keeper', $this->text($values, 'keeper'), 'UQR08 returned VT values and VT codes, and no ABI codes. Ionad has no verified keeper control for those values.');
        if ($this->dayParking($values) === null) {
            $this->reviewRow($rows, 'Daytime parking', $this->text($values, 'daytime_parking'), 'Driveway, garage, street, and car park do not match At home, an office car park, a public car park, or street away from home.', 'mismatch');
        }
        if ($this->nightParking($values) === null && $this->text($values, 'overnight_parking') !== null) {
            $this->reviewRow($rows, 'Overnight parking', $this->text($values, 'overnight_parking'), 'Garage, street, and car park do not say whether the place is locked, outside home, or public. Driveway maps to Drive. Choose the overnight place when the distinction matters.', 'mismatch');
        }
        $this->useNotice($rows, $values['usage'] ?? null);
        $this->reviewRow($rows, 'Private mileage', $this->text($values, 'private_mileage'), 'Ionad personal mileage is filled from annual mileage only. Private mileage stays for the agent to check.');
        $this->reviewRow($rows, 'Business mileage', $this->text($values, 'business_mileage'), 'Ionad has no separate verified business-mileage control in this extension.');
        if ($this->text($values, 'ncb_years') === null) {
            $rows[] = ['field' => 'No claims bonus', 'source' => 'No answer', 'reason' => 'Eòlas has no number of no-claims years.', 'status' => 'unanswered'];
        } elseif ($this->integer($values['ncb_years'] ?? null) === null) {
            $this->reviewRow($rows, 'No claims bonus', $this->text($values, 'ncb_years'), 'The saved no-claims answer is not a number of years.', 'mismatch');
        }
        if ($this->text($values, 'employment_status') !== null && $this->employment($values['employment_status'] ?? null) === null) {
            $this->reviewRow($rows, 'Employment status', $this->text($values, 'employment_status'), 'This employment status does not have the same meaning as an Ionad status.', 'mismatch');
        }
        $household = $this->text($values, 'household_vehicles');
        if ($household !== null && $this->household($household) === null) {
            $this->reviewRow($rows, 'Cars at the household', $household, 'The household total is outside 1 to 9, so it is not written into the Ionad list.', 'mismatch');
        }
        $this->disclosure($rows, 'Claims', $values['claims'] ?? null, $this->text($values, 'claim_details'), 'claim description');
        $this->disclosure($rows, 'Convictions', $values['convictions'] ?? null, $this->text($values, 'conviction_details'), 'conviction description');
        $this->disclosure($rows, 'Medical condition', $values['medical_condition'] ?? null, $this->text($values, 'medical_details'), 'medical description');
        $this->reviewRow($rows, 'Voluntary excess', $this->text($values, 'voluntary_excess'), 'The ERS pages opened from Eòlas have no voluntary-excess control.');
        $this->reviewRow($rows, 'Policy start', $this->text($values, 'inception_date'), 'The extension field map has no policy-start control.');
        $this->reviewRow($rows, 'Licence held from', $this->text($values, 'licence_date'), 'A held-from date is not the same as the Ionad licence issue date.');
        if ($this->text($values, 'licence_number') !== null) {
            $rows[] = ['field' => 'Licence number', 'source' => 'Recorded', 'reason' => 'The extension never fills a driving licence number.', 'status' => 'unverified'];
        }
        $this->reviewRow($rows, 'Disclosures', $this->text($values, 'disclosures'), 'Underwriting disclosures have no verified Ionad control.');
        $drivers = is_array($risk['additional_drivers'] ?? null) ? $risk['additional_drivers'] : [];
        $driverAnswer = $this->additionalDriverAnswer($risk);

        if ($driverAnswer === null && $drivers === []) {
            $rows[] = [
                'field' => 'Additional drivers',
                'source' => 'None recorded',
                'reason' => 'Eòlas has not explicitly said whether there are additional drivers. No is not assumed.',
                'status' => 'review',
            ];
        } elseif ($driverAnswer === 'Yes') {
            $rows[] = [
                'field' => 'Additional drivers',
                'source' => $drivers === [] ? 'Yes' : (string) count($drivers),
                'reason' => 'Yes can be selected. Driver details stay for the agent to add. The extension does not submit the add-driver form.',
                'status' => 'review',
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array{field: string, source: string, reason: string, status: string}>  $rows
     */
    private function reviewRow(array &$rows, string $field, ?string $source, string $reason, string $status = 'unverified'): void
    {
        if ($source === null || $source === '') {
            return;
        }

        $rows[] = ['field' => $field, 'source' => $source, 'reason' => $reason, 'status' => $status];
    }

    /**
     * @param  list<array{field: string, source: string, reason: string, status: string}>  $rows
     */
    private function always(array &$rows, string $field, ?string $source, string $reason): void
    {
        if ($source === null || $source === '') {
            $rows[] = ['field' => $field, 'source' => 'No answer', 'reason' => 'Eòlas has no answer. '.$reason, 'status' => 'unanswered'];

            return;
        }

        $rows[] = ['field' => $field, 'source' => $source, 'reason' => $reason, 'status' => 'unverified'];
    }

    /**
     * @param  list<array{field: string, source: string, reason: string, status: string}>  $rows
     */
    private function useNotice(array &$rows, mixed $usage): void
    {
        $value = $this->plain($usage);

        if ($value === null) {
            $rows[] = ['field' => 'Vehicle use', 'source' => 'No answer', 'reason' => 'Eòlas has no answer for social, commuting, or business use.', 'status' => 'unanswered'];
            $rows[] = ['field' => 'Business use', 'source' => 'No answer', 'reason' => 'Eòlas has no answer. Business use is not given an Ionad code.', 'status' => 'unanswered'];

            return;
        }

        if ($value === 'social') {
            $rows[] = ['field' => 'Business use', 'source' => 'Not selected', 'reason' => 'Vehicle use is social only. Business use was not selected and is not filled.', 'status' => 'review'];

            return;
        }

        $rows[] = [
            'field' => 'Vehicle use',
            'source' => $value,
            'reason' => 'Commuting and business use are not filled. Commuting is not treated as social use, and business use is not given an Ionad code.',
            'status' => 'unverified',
        ];
        $rows[] = [
            'field' => 'Business use',
            'source' => $value === 'business' ? 'business' : $value,
            'reason' => 'Business use is not given an Ionad code.',
            'status' => 'unverified',
        ];
    }

    /**
     * @param  list<array{field: string, source: string, reason: string, status: string}>  $rows
     */
    private function disclosure(array &$rows, string $field, mixed $answer, ?string $detail, string $detailName): void
    {
        $value = $this->plain($answer);

        if ($value === null) {
            $rows[] = ['field' => $field, 'source' => 'No answer', 'reason' => 'Eòlas has no '.$detailName.'.', 'status' => 'unanswered'];

            return;
        }

        if (in_array($value, ['no', 'N'], true) && ($detail === null || $detail === '')) {
            return;
        }

        if ($detail !== null && $detail !== '') {
            $rows[] = ['field' => $field, 'source' => $detail, 'reason' => 'The yes or no answer can fill. The '.$detailName.' has no verified Ionad control.', 'status' => 'review'];

            return;
        }

        $rows[] = [
            'field' => $field,
            'source' => $this->yesNo($value) ?? $value,
            'reason' => 'The yes or no answer can fill. No '.$detailName.' is recorded.',
            'status' => 'review',
        ];
    }

    /**
     * @param  array<string, mixed>  $target
     */
    private function keep(array &$target, string $key, ?string $value): void
    {
        if ($value !== null && $value !== '') {
            $target[$key] = $value;
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    /**
     * @param  array<string, mixed>  $risk
     */
    private function selectionLabel(array $risk, string $key): ?string
    {
        $selection = $risk['selections'][$key] ?? null;

        return is_array($selection) ? $this->plain($selection['label'] ?? null) : null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function text(array $values, string $key): ?string
    {
        return $this->plain($values[$key] ?? null);
    }

    private function plain(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function integer(mixed $value): ?int
    {
        $text = $this->plain($value);

        return $text !== null && preg_match('/^\d+$/', $text) ? (int) $text : null;
    }

    private function usage(mixed $value): ?string
    {
        return match ($this->plain($value)) {
            'social' => 'Social use only',
            default => null,
        };
    }

    private function ersUse(mixed $value): ?string
    {
        return match ($this->plain($value)) {
            'social' => 'Social, Domestic and Pleasure',
            default => null,
        };
    }

    private function cover(mixed $value): ?string
    {
        return match (MotorCoverType::normalise($this->plain($value))) {
            MotorCoverType::Comprehensive => 'Comprehensive',
            MotorCoverType::ThirdPartyFireTheft => 'Third Party, Fire and Theft',
            MotorCoverType::ThirdParty => 'Third Party Only',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $risk
     */
    private function gender(array $values, array $risk): ?string
    {
        return $this->selectionLabel($risk, 'gender') ?? match ($this->plain($values['gender'] ?? null)) {
            'male', 'M' => 'Male',
            'female', 'F' => 'Female',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $risk
     */
    private function fuel(array $values, array $risk): ?string
    {
        return $this->selectionLabel($risk, 'fuel') ?? match ($this->plain($values['fuel'] ?? null)) {
            'petrol' => 'Petrol',
            'diesel' => 'Diesel',
            'hybrid' => 'Hybrid',
            'electric' => 'Electric',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $risk
     */
    private function marital(array $values, array $risk): ?string
    {
        return $this->selectionLabel($risk, 'marital_status') ?? match ($this->plain($values['marital_status'] ?? null)) {
            'married' => 'Married',
            'single' => 'Single',
            'divorced' => 'Divorced',
            'widowed' => 'Widowed',
            'separated' => 'Separated',
            'civil_partnership' => 'Civil partnership',
            'cohabiting' => 'Living with partner',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function overnight(array $values): ?string
    {
        return match ($this->plain($values['ionad_night_location'] ?? null)) {
            '4' => 'Drive',
            '10' => 'Locked garage',
            '11' => 'Unlocked garage',
            '12' => 'Street outside home',
            '13' => 'Street away from home',
            '7' => 'Locked compound',
            default => match ($this->plain($values['overnight_parking'] ?? null)) {
                'driveway' => 'Drive',
                default => null,
            },
        };
    }

    private function readable(?string $value): ?string
    {
        if ($value === null || preg_match('/^\d+$/', $value) === 1 || preg_match('/^[A-Z0-9]{2,6}$/', $value) === 1) {
            return null;
        }

        return $value;
    }

    private function digits(mixed $value): ?string
    {
        $number = $this->integer($value);

        return $number === null ? null : (string) $number;
    }

    private function upper(?string $value): ?string
    {
        return $value === null ? null : strtoupper($value);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function dayParking(array $values): ?string
    {
        $specific = $this->plain($values['ionad_day_location'] ?? null);

        return in_array($specific, ['VKD1', 'VKD2', 'VKD3', 'VKD4', 'VKD5'], true) ? $specific : null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function nightParking(array $values): ?string
    {
        $specific = $this->plain($values['ionad_night_location'] ?? null);

        if (in_array($specific, ['4', '12', '10', '11', '13', '7'], true)) {
            return $specific;
        }

        return match ($this->plain($values['overnight_parking'] ?? null)) {
            'driveway' => 'Driveway',
            default => null,
        };
    }

    private function household(mixed $value): ?int
    {
        $count = $this->integer($value);

        return $count !== null && $count >= 1 && $count <= 9 ? $count : null;
    }

    private function otherVehicle(mixed $value): ?string
    {
        $code = $this->plain($value);

        return in_array($code, ['1VE', 'UVE', 'COVE', 'CXVE'], true) ? $code : null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $risk
     */
    private function industry(array $values, array $risk): ?string
    {
        $label = $this->selectionLabel($risk, 'employer_business_type');

        if ($label !== null) {
            return $label;
        }

        $stored = $this->text($values, 'industry') ?? $this->text($values, 'employer_business_type');

        return $stored !== null && preg_match('/^\d+$/', $stored) === 1 ? null : $stored;
    }

    /**
     * @param  array<string, mixed>  $risk
     */
    private function additionalDriverAnswer(array $risk): ?string
    {
        $choice = $this->plain($risk['additional_driver_choice'] ?? null);
        $drivers = is_array($risk['additional_drivers'] ?? null) ? $risk['additional_drivers'] : [];

        if ($drivers !== []) {
            return 'Yes';
        }

        return match ($choice) {
            'yes' => 'Yes',
            'no' => 'No',
            default => null,
        };
    }

    private function employment(mixed $value): ?string
    {
        return match ($this->plain($value)) {
            'employed', 'E' => 'Employed',
            'self_employed', 'S' => 'Self-employed',
            'unemployed', 'U' => 'Unemployed',
            'retired', 'R' => 'Retired',
            'homemaker', 'H' => 'House Person',
            'F' => 'Full/Part Time Education',
            'N' => 'Not Employed Due To Disability/Illness',
            default => null,
        };
    }

    private function licence(mixed $value): ?string
    {
        return match ($this->plain($value)) {
            'full' => 'Full',
            'provisional' => 'Provisional',
            default => null,
        };
    }

    private function yesNo(mixed $value): ?string
    {
        return match ($this->plain($value)) {
            'yes', 'Y' => 'Yes',
            'no', 'N' => 'No',
            default => null,
        };
    }
}
