<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\Nvt\PrivateCarNvtLists;
use App\Models\Brand;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Derives stored motor answers from the questions an agent actually sees.
 * It does not invent a declaration, and it leaves an existing duration in place
 * until the agent supplies the date that duration should be calculated from.
 */
class MotorJourneyAnswers
{
    /**
     * @var list<string>
     */
    private array $businessUses = [
        'employer_business',
        'personal_business',
        'another_business',
        'carriage_of_goods',
        'extended_use',
    ];

    public function __construct(
        private HostedQuotesEnumerationService $lists,
        private PrivateCarProvider $providers,
        private PrivateCarNvtLists $nvtLists,
    ) {}

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $previous
     * @return array<string, mixed>
     */
    public function derive(array $values, array $previous = [], ?Brand $brand = null): array
    {
        $values = $this->overnightPostcode($values);
        $values = $this->businessMileage($values);
        $values = $this->inactiveAnswers($values);
        $values = $this->licenceDuration($values, $previous, $brand);
        $values = $this->residencyDuration($values, $previous, $brand);

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    public function mileageErrors(array $values, string $prefix = 'risk.', string $product = 'private_car'): array
    {
        $errors = [];

        foreach ([
            'annual_mileage' => $values['annual_mileage'] ?? null,
            'private_mileage' => $values['private_mileage'] ?? null,
            'business_mileage' => $values['business_mileage'] ?? null,
        ] as $name => $raw) {
            if ($this->filled($raw) && $this->miles($raw) === null) {
                $errors[$prefix.$name] = 'Enter the mileage as a whole number of miles.';
            }
        }

        if ($errors !== []) {
            return $errors;
        }

        $resolved = $this->businessMileage($values);
        $annual = $this->miles($resolved['annual_mileage'] ?? null);
        $private = $this->miles($resolved['private_mileage'] ?? null);
        $business = $this->miles($resolved['business_mileage'] ?? null);

        if ($product === 'taxi') {
            if ($this->taxiMileageSplitRequired($values) && $annual !== null && $private !== null && $business !== null && ($private + $business) !== $annual) {
                $errors[$prefix.'business_mileage'] = 'Private mileage and business mileage must add up to the annual mileage.';
            }

            return $errors;
        }

        if (! $this->mileageSplitRequired($values)) {
            return $errors;
        }

        if ($annual === null || $private === null || $business === null) {
            if ($private === null) {
                $errors[$prefix.'private_mileage'] = 'Enter the private mileage.';
            }

            if ($business === null) {
                $errors[$prefix.'business_mileage'] = 'Enter the business mileage.';
            }

            return $errors;
        }

        if (($private + $business) !== $annual) {
            $errors[$prefix.'business_mileage'] = 'Private mileage and business mileage must add up to the annual mileage.';
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $previous
     * @return array<string, string>
     */
    public function completionErrors(string $section, array $values, array $previous = [], ?Brand $brand = null): array
    {
        $errors = [];

        if ($section === 'address' && ($values['vehicle_kept_at_address'] ?? '') === 'no' && ! $this->filled($values['overnight_postcode'] ?? null)) {
            $errors['risk.overnight_postcode'] = 'Enter the postcode where the vehicle is kept overnight.';
        }

        if ($section === 'vehicle') {
            $errors = array_merge($errors, $this->mileageErrors($values));
        }

        if ($section === 'driver') {
            $needsBusiness = $this->employmentNeedsBusiness($values);

            if ($this->usesNvt($brand)) {
                if ($needsBusiness) {
                    $businessError = $this->nvtBusinessError($values['employers_business'] ?? null);

                    if ($businessError !== null) {
                        $errors['risk.employers_business'] = $businessError;
                    }
                }
            } else {
                if ($needsBusiness && ! $this->filled($values['employer_business_type'] ?? null)) {
                    $errors['risk.employer_business_type'] = 'Choose the employer\'s business.';
                }
                if ($needsBusiness && ! $this->filled($values['occupation_full_time'] ?? null)) {
                    $errors['risk.occupation_full_time'] = 'Choose whether the occupation is full time.';
                }
            }
            if (! $this->filled($values['licence_date'] ?? null) && ! $this->filled($previous['licence_held'] ?? $values['licence_held'] ?? null)) {
                $errors['risk.licence_date'] = 'Enter the date the licence was obtained.';
            }
            if (($values['uk_resident_since_birth'] ?? '') === 'no' && ! $this->filled($values['uk_resident_since'] ?? null) && ! $this->filled($previous['residency_period'] ?? null)) {
                $errors['risk.uk_resident_since'] = 'Enter the date UK residency started.';
            }
        }

        return $errors;
    }

    public function completeYears(DateTimeInterface|string $from, DateTimeInterface|string $asOf): ?int
    {
        $start = $this->date($from);
        $end = $this->date($asOf);

        if ($start === null || $end === null || $start->greaterThan($end)) {
            return null;
        }

        return (int) $start->diff($end)->y;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function overnightPostcode(array $values): array
    {
        if (($values['vehicle_kept_at_address'] ?? '') === 'yes' && $this->filled($values['postcode'] ?? null)) {
            $values['overnight_postcode'] = trim((string) $values['postcode']);
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function businessMileage(array $values): array
    {
        if ($this->pleasureMileage($values)) {
            $values['business_mileage'] = '0';

            if ($this->filled($values['annual_mileage'] ?? null)) {
                $values['private_mileage'] = trim((string) $values['annual_mileage']);
            }

            return $values;
        }

        if (! $this->mileageSplitRequired($values)) {
            return $values;
        }

        $annual = $this->miles($values['annual_mileage'] ?? null);
        $private = $this->miles($values['private_mileage'] ?? null);
        $business = $this->miles($values['business_mileage'] ?? null);

        if ($annual === null) {
            return $values;
        }

        if ($private === null && $business !== null && $business <= $annual) {
            $values['private_mileage'] = (string) ($annual - $business);
        } elseif ($business === null && $private !== null && $private <= $annual) {
            $values['business_mileage'] = (string) ($annual - $private);
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function inactiveAnswers(array $values): array
    {
        $dependents = [
            'vehicle_modified' => ['modification_details'],
            'convictions' => ['conviction_details', 'conviction_date'],
            'claims' => ['claim_details', 'claim_date', 'claim_value'],
            'medical_condition' => ['medical_details'],
        ];

        foreach ($dependents as $parent => $children) {
            if (! in_array(strtolower(trim((string) ($values[$parent] ?? ''))), ['no', 'n'], true)) {
                continue;
            }

            foreach ($children as $child) {
                $values[$child] = null;
            }
        }

        $status = trim((string) ($values['employment_status'] ?? ''));

        if ($status !== '' && ! $this->employmentNeedsBusiness($values)) {
            $values['employers_business'] = null;
            $values['employer_business_type'] = null;
            $values['occupation_full_time'] = null;
        }

        if (strtolower(trim((string) ($values['additional_driver_choice'] ?? ''))) === 'no') {
            $values['additional_driver_first_name'] = null;
            $values['additional_driver_surname'] = null;
            $values['additional_driver_date_of_birth'] = null;
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function pleasureMileage(array $values): bool
    {
        if ($this->mileageSplitRequired($values)) {
            return false;
        }

        $employer = strtolower(trim((string) ($values['employer_business'] ?? '')));

        return in_array($employer, ['no', 'n'], true) || $this->usageIsPleasureOnly($values);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function mileageSplitRequired(array $values): bool
    {
        return $this->businessUseSelected($values) || $this->usageIncludesBusiness($values);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function usageIsPleasureOnly(array $values): bool
    {
        $label = $this->usageLabel($values);

        if ($label === '') {
            return false;
        }

        return preg_match('/social|pleasure|\bsdp\b/i', $label) === 1
            && preg_match('/business/i', $label) !== 1;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function usageIncludesBusiness(array $values): bool
    {
        $label = $this->usageLabel($values);

        return $label !== '' && preg_match('/business/i', $label) === 1;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function usageLabel(array $values): string
    {
        $usage = trim((string) ($values['usage'] ?? ''));

        if ($usage === '') {
            return '';
        }

        $options = $this->nvtLists->options('Usage');

        return trim((string) ($options[$usage] ?? $usage));
    }

    private function miles(mixed $value): ?int
    {
        if (! $this->filled($value)) {
            return null;
        }

        $text = trim((string) $value);

        if (preg_match('/^\d+$/', $text) !== 1) {
            return null;
        }

        return (int) $text;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $previous
     * @return array<string, mixed>
     */
    private function licenceDuration(array $values, array $previous, ?Brand $brand): array
    {
        if (! $this->filled($values['licence_date'] ?? null)) {
            return $values;
        }

        $dateChanged = (string) ($values['licence_date'] ?? '') !== (string) ($previous['licence_date'] ?? '');
        $coverChanged = (string) ($values['inception_date'] ?? '') !== (string) ($previous['inception_date'] ?? '');

        if (! $dateChanged && ! $coverChanged && $this->filled($previous['licence_held'] ?? null)) {
            return $values;
        }

        $years = $this->completeYears((string) $values['licence_date'], $this->asOf($values));

        if ($years === null) {
            return $values;
        }

        $values['licence_held'] = (string) $years;
        $values['licence_unit'] = $this->yearsUnit($brand, 'Person/LicUnit');

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $previous
     * @return array<string, mixed>
     */
    private function residencyDuration(array $values, array $previous, ?Brand $brand): array
    {
        if ($this->usesNvt($brand)) {
            return $this->nvtResidency($values);
        }

        $sinceBirth = (string) ($values['uk_resident_since_birth'] ?? '');

        if ($sinceBirth === 'yes' && $this->filled($values['date_of_birth'] ?? null)) {
            $years = $this->completeYears((string) $values['date_of_birth'], $this->asOf($values));

            if ($years !== null) {
                $values['residency_period'] = (string) $years;
                $values['residency_unit'] = $this->yearsUnit($brand, 'Person/ResUnit');
            }

            return $values;
        }

        if ($sinceBirth !== 'no' || ! $this->filled($values['uk_resident_since'] ?? null)) {
            return $values;
        }

        $years = $this->completeYears((string) $values['uk_resident_since'], $this->asOf($values));

        if ($years === null) {
            return $values;
        }

        $values['residency_period'] = (string) $years;
        $values['residency_unit'] = $this->yearsUnit($brand, 'Person/ResUnit');

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function taxiMileageSplitRequired(array $values): bool
    {
        $usage = strtolower(trim((string) ($values['usage'] ?? '')));

        if ($usage === '') {
            return false;
        }

        return ! in_array($usage, ['sdp', 'sdpc'], true)
            && ! str_contains($usage, 'pleasure only')
            && ! str_contains($usage, 'commuting to a single place of work');
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function businessUseSelected(array $values): bool
    {
        foreach ($this->businessUses as $name) {
            if (in_array(strtolower(trim((string) ($values[$name] ?? ''))), ['yes', 'y'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function usesNvt(?Brand $brand): bool
    {
        return $brand instanceof Brand && $this->providers->questions($brand) === 'nvt';
    }

    private function nvtBusinessError(mixed $value): ?string
    {
        $code = trim((string) $value);

        if ($code === '') {
            return 'Choose the employer\'s business.';
        }

        $options = $this->nvtLists->options('MainEmployment');

        if ($options !== [] && ! array_key_exists($code, $options)) {
            return 'That employer\'s business is not on the NVT list for this question.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function nvtResidency(array $values): array
    {
        $sinceBirth = strtolower(trim((string) ($values['uk_resident_since_birth'] ?? '')));

        if (in_array($sinceBirth, ['yes', 'no'], true)) {
            $values['residents_since_birth'] = $sinceBirth;
        }

        if ($sinceBirth === 'yes') {
            $values['resident_date'] = null;
        }

        if ($sinceBirth === 'no' && $this->filled($values['uk_resident_since'] ?? null)) {
            $values['resident_date'] = $values['uk_resident_since'];
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function employmentNeedsBusiness(array $values): bool
    {
        $status = strtoupper(trim((string) ($values['employment_status'] ?? '')));

        return in_array($status, ['E', 'T', 'D', 'S', 'C', 'K', 'L', 'V', 'M', 'Q'], true)
            || in_array(strtolower($status), ['employed', 'self_employed'], true);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function asOf(array $values): string
    {
        return $this->filled($values['inception_date'] ?? null)
            ? (string) $values['inception_date']
            : CarbonImmutable::now()->toDateString();
    }

    private function yearsUnit(?Brand $brand, string $path): string
    {
        if ($brand instanceof Brand) {
            $options = $this->lists->providerFieldOptions($brand, 'Motor', $path);

            foreach ($options as $code => $label) {
                if (preg_match('/^years?$/i', trim((string) $label)) === 1) {
                    return (string) $code;
                }
            }
        }

        return 'Y';
    }

    private function date(DateTimeInterface|string $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->startOfDay();
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function filled(mixed $value): bool
    {
        return is_scalar($value) && trim((string) $value) !== '';
    }
}
