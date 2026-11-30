<?php

namespace App\Services\Underwriting;

use App\Enums\RecordStatus;
use App\Models\InsurerAppetiteRule;
use App\Models\InsurerMatrixEntry;
use App\Models\Quotation;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class InsurerAppetiteEvaluator
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function forQuotation(Quotation $quotation): array
    {
        if ($quotation->brand?->code !== 'HBR' || $quotation->product?->code !== 'private_car') {
            return [];
        }

        $values = is_array($quotation->latestVersion?->proposal_data['motor_risk']['values'] ?? null)
            ? $quotation->latestVersion->proposal_data['motor_risk']['values']
            : [];
        $entries = InsurerMatrixEntry::query()
            ->where('product_code', 'private_car')
            ->where('status', RecordStatus::Active)
            ->with(['rules' => fn ($query) => $query->where('status', RecordStatus::Active)->where('review_status', 'approved')])
            ->orderBy('name')
            ->get();

        return $entries->map(fn (InsurerMatrixEntry $entry): array => $this->assess($entry, $values))->all();
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function assess(InsurerMatrixEntry $entry, array $values): array
    {
        $warnings = [];
        $unchecked = [];
        $outside = false;
        $refer = false;
        $advisory = false;
        $today = Carbon::now('Europe/London')->startOfDay();

        $rules = $entry->relationLoaded('rules')
            ? $entry->rules
            : $entry->rules()->where('status', RecordStatus::Active)->where('review_status', 'approved')->get();

        if ($rules->isEmpty()) {
            return $this->result($entry, 'not_checked', 'Appetite not fully checked', [], ['No manager-approved rules are active for this insurer.']);
        }

        foreach ($rules as $rule) {
            if (! $rule instanceof InsurerAppetiteRule) {
                continue;
            }

            if ($rule->effective_on instanceof CarbonInterface && $rule->effective_on->copy()->startOfDay()->gt($today)) {
                continue;
            }

            $decision = $this->decide($rule, $values);

            if ($decision === 'unchecked') {
                $unchecked[] = $rule->explanation;

                continue;
            }

            if ($decision !== 'conflict') {
                continue;
            }

            $warnings[] = $this->warning($rule, $values);

            if ($rule->outcome === 'outside_appetite') {
                $outside = true;
            } elseif ($rule->outcome === 'refer') {
                $refer = true;
            } else {
                $advisory = true;
            }
        }

        if ($outside) {
            return $this->result($entry, 'outside', 'Outside stated appetite', $warnings, $unchecked);
        }

        if ($refer) {
            return $this->result($entry, 'refer', 'Refer / Check with underwriter', $warnings, $unchecked);
        }

        if ($unchecked !== []) {
            return $this->result($entry, 'not_checked', 'Appetite not fully checked', $warnings, $unchecked);
        }

        if ($advisory) {
            return $this->result($entry, 'advisory', 'Advisory guidance applies', $warnings, []);
        }

        return $this->result($entry, 'clear', 'No conflicts in the checked rules', [], []);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function decide(InsurerAppetiteRule $rule, array $values): string
    {
        $applies = $rule->applies_when;

        if (is_array($applies) && isset($applies['field'], $applies['value'])) {
            $actual = $this->text($values, (string) $applies['field']);

            if ($actual === null) {
                return 'unchecked';
            }

            if (strcasecmp($actual, (string) $applies['value']) !== 0) {
                return 'skip';
            }
        }

        return match ($rule->operator) {
            'minimum' => $this->minimum($rule, $values),
            'maximum' => $this->maximum($rule, $values),
            'not_accepted' => $this->licence($rule, $values),
            'excluded_prefix' => $this->postcode($rule, $values),
            'excluded_value' => $this->profession($rule, $values),
            'required_above' => $this->tracker($rule, $values),
            'minimum_months' => $this->experience($rule, $values),
            default => 'unchecked',
        };
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function minimum(InsurerAppetiteRule $rule, array $values): string
    {
        if ($rule->category === 'vehicle_value') {
            $amount = $this->money($values['vehicle_value'] ?? null);

            if ($amount === null) {
                return 'unchecked';
            }

            return $amount < (float) $rule->value ? 'conflict' : 'clear';
        }

        $actual = $rule->category === 'residency' ? $this->residencyYears($values) : $this->age($values);

        if ($actual === null) {
            return 'unchecked';
        }

        return $actual < (int) $rule->value ? 'conflict' : 'clear';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function maximum(InsurerAppetiteRule $rule, array $values): string
    {
        if ($rule->category === 'vehicle_value') {
            $amount = $this->money($values['vehicle_value'] ?? null);

            if ($amount === null) {
                return 'unchecked';
            }

            return $amount > (float) $rule->value ? 'conflict' : 'clear';
        }

        if ($rule->category === 'mileage') {
            $miles = $this->money($values['annual_mileage'] ?? null);

            if ($miles === null) {
                return 'unchecked';
            }

            return $miles > (float) $rule->value ? 'conflict' : 'clear';
        }

        $age = $this->age($values);

        if ($age === null) {
            return 'unchecked';
        }

        return $age > (int) $rule->value ? 'conflict' : 'clear';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function licence(InsurerAppetiteRule $rule, array $values): string
    {
        $type = strtolower(trim((string) ($values['licence_type'] ?? '')));
        $country = strtolower(trim((string) ($values['licence_country'] ?? '')));

        if ($type === '' && $country === '') {
            return 'unchecked';
        }

        if ($rule->value === 'provisional') {
            return $type === 'provisional' ? 'conflict' : 'clear';
        }

        if ($rule->value === 'international') {
            return $type === 'international' || str_contains($country, 'international') ? 'conflict' : 'clear';
        }

        return 'unchecked';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function postcode(InsurerAppetiteRule $rule, array $values): string
    {
        $postcode = strtoupper((string) preg_replace('/\s+/', '', (string) ($values['postcode'] ?? $values['overnight_postcode'] ?? '')));

        if ($postcode === '') {
            return 'unchecked';
        }

        return str_starts_with($postcode, strtoupper($rule->value)) ? 'conflict' : 'clear';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function profession(InsurerAppetiteRule $rule, array $values): string
    {
        $profession = $this->text($values, 'sporting_profession');

        if ($profession === null) {
            return 'unchecked';
        }

        return strcasecmp($profession, $rule->value) === 0 ? 'conflict' : 'clear';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function tracker(InsurerAppetiteRule $rule, array $values): string
    {
        $amount = $this->money($values['vehicle_value'] ?? null);

        if ($amount === null) {
            return 'unchecked';
        }

        if ($amount <= (float) $rule->value) {
            return 'clear';
        }

        $tracker = strtolower(trim((string) ($values['tracker_fitted'] ?? '')));

        return in_array($tracker, ['yes', 'y'], true) ? 'clear' : 'conflict';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function experience(InsurerAppetiteRule $rule, array $values): string
    {
        $months = $this->licenceMonths($values);

        if ($months === null) {
            return 'unchecked';
        }

        return $months < (int) $rule->value ? 'conflict' : 'clear';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function warning(InsurerAppetiteRule $rule, array $values): string
    {
        if ($rule->category === 'vehicle_value' && $rule->operator === 'minimum') {
            $amount = $this->money($values['vehicle_value'] ?? null);

            return 'Vehicle value '.$this->pounds($amount).' is below the minimum of '.$this->pounds((float) $rule->value).'.';
        }

        if ($rule->category === 'vehicle_value' && $rule->operator === 'maximum') {
            $amount = $this->money($values['vehicle_value'] ?? null);

            return 'Vehicle value '.$this->pounds($amount).' is above the maximum of '.$this->pounds((float) $rule->value).'.';
        }

        if ($rule->operator === 'not_accepted' && $rule->value === 'international') {
            return 'International driving licences are not accepted under the configured criteria.';
        }

        if ($rule->operator === 'not_accepted' && $rule->value === 'provisional') {
            return 'Provisional driving licences are not accepted under the configured criteria.';
        }

        if ($rule->category === 'age' && $rule->operator === 'minimum') {
            return 'Driver age '.$this->age($values).' is below the minimum of '.$rule->value.'.';
        }

        if ($rule->category === 'age' && $rule->operator === 'maximum') {
            return 'Driver age '.$this->age($values).' is above the maximum of '.$rule->value.'.';
        }

        if ($rule->operator === 'minimum_months') {
            return 'Driving experience of '.$this->licenceMonths($values).' months is below the minimum of '.$rule->value.' months.';
        }

        if ($rule->operator === 'excluded_prefix') {
            $place = match (strtoupper($rule->value)) {
                'BT' => 'Northern Ireland',
                'JE' => 'Jersey',
                default => 'the excluded area',
            };

            return 'The postcode is in '.$place.', which is excluded under the configured criteria.';
        }

        return $rule->explanation;
    }

    /**
     * @param  array<int, string>  $warnings
     * @param  array<int, string>  $unchecked
     * @return array<string, mixed>
     */
    private function result(InsurerMatrixEntry $entry, string $status, string $headline, array $warnings, array $unchecked): array
    {
        return [
            'entry_id' => $entry->id,
            'name' => $entry->displayName(),
            'status' => $status,
            'headline' => $headline,
            'warnings' => array_values(array_unique($warnings)),
            'unchecked' => array_values(array_unique($unchecked)),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function age(array $values): ?int
    {
        $dob = $this->date($values['date_of_birth'] ?? null);

        if (! $dob instanceof CarbonInterface) {
            return null;
        }

        return $dob->diffInYears(Carbon::now('Europe/London')->startOfDay());
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function residencyYears(array $values): ?int
    {
        if (strtolower(trim((string) ($values['uk_resident_since_birth'] ?? ''))) === 'yes') {
            return 120;
        }

        $since = $this->date($values['uk_resident_since'] ?? null);

        if ($since instanceof CarbonInterface) {
            return $since->diffInYears(Carbon::now('Europe/London')->startOfDay());
        }

        $period = $this->money($values['residency_period'] ?? null);
        $unit = strtolower((string) ($values['residency_unit'] ?? ''));

        if ($period === null || $unit === '') {
            return null;
        }

        if (str_contains($unit, 'month')) {
            return (int) floor($period / 12);
        }

        if (str_contains($unit, 'year')) {
            return (int) $period;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function licenceMonths(array $values): ?int
    {
        $from = $this->date($values['licence_date'] ?? null);

        if ($from instanceof CarbonInterface) {
            return $from->diffInMonths(Carbon::now('Europe/London')->startOfDay());
        }

        $held = $this->money($values['licence_held'] ?? null);
        $unit = strtolower(trim((string) ($values['licence_unit'] ?? '')));

        if ($held === null || $unit === '') {
            return null;
        }

        if (str_contains($unit, 'year')) {
            return (int) round($held * 12);
        }

        if (str_contains($unit, 'month')) {
            return (int) $held;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function text(array $values, string $field): ?string
    {
        $value = trim((string) ($values[$field] ?? ''));

        if ($field === 'sporting_profession' && strcasecmp($value, 'other') === 0) {
            $value = trim((string) ($values['sporting_profession_other'] ?? ''));
        }

        return $value === '' ? null : $value;
    }

    private function date(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value, 'Europe/London')->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function money(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $clean = str_replace([',', '£', ' '], '', trim($value));

        if ($clean === '' || ! is_numeric($clean)) {
            return null;
        }

        return (float) $clean;
    }

    private function pounds(?float $amount): string
    {
        if ($amount === null) {
            return 'not recorded';
        }

        $formatted = number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2);

        return '£'.$formatted;
    }
}
