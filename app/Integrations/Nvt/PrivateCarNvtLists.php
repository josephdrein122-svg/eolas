<?php

namespace App\Integrations\Nvt;

/**
 * Matches saved Private Car answers to MV enumeration codes returned by NVT.
 * A code is used only when it is present on the retrieved MV list.
 */
class PrivateCarNvtLists
{
    /**
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    public function apply(array $answers): array
    {
        if ($this->text($answers['usage'] ?? null) === null && $this->text($answers['usage_label'] ?? null) === null) {
            $business = ['personal_business', 'employer_business', 'another_business', 'carriage_of_goods', 'extended_use'];
            $businessAnswered = false;
            $businessUse = false;

            foreach ($business as $field) {
                if ($this->text($answers[$field] ?? null) === null) {
                    continue;
                }

                $businessAnswered = true;
                $businessUse = $businessUse || $this->affirmative($answers[$field] ?? null);
            }

            if ($businessAnswered && ! $businessUse && $this->negative($answers['commuting'] ?? null)) {
                $answers['usage'] = 'social';
            } elseif ($businessAnswered && ! $businessUse && $this->affirmative($answers['commuting'] ?? null)) {
                $answers['usage'] = 'commuting';
            }
        }

        $answers['nvt_cover_code'] = $this->resolve('CoverType', $answers['nvt_cover_code'] ?? null, $answers['cover_label'] ?? $answers['cover_type'] ?? null, [
            'comprehensive' => ['Comprehensive'],
            'third_party_fire_theft' => ['Third Party Fire & Theft', 'Third party, fire and theft', 'Third party fire and theft'],
            'third_party' => ['Third Party Only', 'Third party only', 'Third party'],
        ]);
        $answers['nvt_usage_code'] = $this->resolve('Usage', $answers['nvt_usage_code'] ?? null, $answers['usage_label'] ?? $answers['usage'] ?? null, [
            'social' => ['Social Domestic & Pleasure Only (SDP)', 'Social, domestic and pleasure', 'Social domestic and pleasure'],
            'commuting' => ['SDP & Commuting to a single place of work or study.', 'Social domestic and pleasure including commuting', 'Commuting'],
            'business' => ['SDP & Business use', 'Business use', 'Business use by the proposer'],
        ]);
        $licenceAliases = [
            'full' => ['Full UK - Manual', 'Full', 'Full UK'],
            'f' => ['Full UK - Manual'],
            'full (uk)' => ['Full UK - Manual'],
            'full uk' => ['Full UK - Manual'],
            'automatic' => ['Full UK - Automatic'],
            'full automatic' => ['Full UK - Automatic'],
            'full uk automatic' => ['Full UK - Automatic'],
            'provisional' => ['Provisional UK', 'Provisional'],
            'other' => ['Other'],
        ];

        $answers['nvt_licence_code'] = $this->resolve('LicenceType', $answers['nvt_licence_code'] ?? null, $answers['licence_label'] ?? $answers['licence_type'] ?? null, $licenceAliases);
        $answers['nvt_occupation_code'] = $this->resolve('MainOccupation', $answers['nvt_occupation_code'] ?? null, $answers['occupation_label'] ?? $answers['occupation'] ?? null, []);
        $answers['nvt_employment_category_code'] = $this->resolve('MainEmploymentCategory', $answers['nvt_employment_category_code'] ?? null, $answers['employment_label'] ?? $answers['employment_status'] ?? null, [
            'employed' => ['Employed'],
            'self_employed' => ['Self-employed', 'Self employed'],
            'retired' => ['Retired'],
            'student' => ['Student', 'Full time education'],
            'unemployed' => ['Unemployed'],
            'homemaker' => ['Househusband/Housewife', 'Household duties', 'Houseperson'],
        ]);
        $answers['nvt_employment_code'] = $this->resolve('MainEmployment', $answers['nvt_employment_code'] ?? null, $answers['employers_business_label'] ?? $answers['employers_business'] ?? $answers['employment_label'] ?? $answers['employment_status'] ?? null, [
            'employed' => ['Employed'],
            'self_employed' => ['Self-employed', 'Self employed'],
            'retired' => ['Retired'],
            'student' => ['Student', 'Full time education'],
            'unemployed' => ['Unemployed'],
            'homemaker' => ['Household duties', 'Houseperson'],
        ]);
        $party = [
            'policyholder' => ['Proposer/Policyholder', 'Proposer', 'Policyholder'],
            'proposer' => ['Proposer/Policyholder'],
            'spouse' => ['Spouse', 'Spouse or partner'],
            'employer' => ['Employer'],
            'leasing' => ['Vehicle Leasing Company', 'Leasing company'],
        ];
        $answers['nvt_owner_code'] = $this->resolve('Owner', $answers['nvt_owner_code'] ?? null, $answers['owner_label'] ?? $answers['owner'] ?? null, $party);
        $answers['nvt_keeper_code'] = $this->resolve('Keeper', $answers['nvt_keeper_code'] ?? null, $answers['keeper_label'] ?? $answers['keeper'] ?? null, $party);
        $answers['nvt_kept_night_code'] = $this->resolve('VehicleKeptNight', $answers['nvt_kept_night_code'] ?? null, $answers['overnight_label'] ?? $answers['overnight_parking'] ?? null, [
            'driveway' => ['Driveway'],
            'garage' => ['Garage'],
            'garaged' => ['Garage'],
            'car_park' => ['Car Park', 'Car park'],
        ]);
        $answers['nvt_kept_day_code'] = $this->resolve('VehicleKeptDay', $answers['nvt_kept_day_code'] ?? null, $answers['daytime_parking'] ?? null, []);
        $answers['nvt_sex_code'] = $this->resolve('Sex', $answers['nvt_sex_code'] ?? null, $answers['sex_label'] ?? $answers['gender'] ?? null, [
            'm' => ['Male'],
            'male' => ['Male'],
            'f' => ['Female'],
            'female' => ['Female'],
        ]);
        $answers['nvt_marital_code'] = $this->resolve('MaritalStatus', $answers['nvt_marital_code'] ?? null, $answers['marital_label'] ?? $answers['marital_status'] ?? null, [
            'married' => ['Married'],
            'single' => ['Single'],
            'divorced' => ['Divorced'],
            'widowed' => ['Widowed'],
            'separated' => ['Separated'],
            'civil_partnership' => ['Civil partnership', 'Civil Partnership'],
            'cohabiting' => ['Common Law', 'Living with partner'],
        ]);
        $answers['nvt_title_code'] = $this->resolve('Title', $answers['nvt_title_code'] ?? null, $answers['title_label'] ?? $answers['title'] ?? null, []);
        $answers['nvt_homeowner_code'] = $this->resolve('HomeOwner', $answers['nvt_homeowner_code'] ?? null, $answers['homeowner_label'] ?? $answers['homeowner'] ?? null, []);
        $answers['nvt_usage_frequency_code'] = $this->resolve('DriverUsageFrequency', $answers['nvt_usage_frequency_code'] ?? null, $answers['usage_frequency_label'] ?? $answers['driver_usage_frequency'] ?? null, [
            'm' => ['Main User'],
            'main' => ['Main User'],
        ]);

        return $answers;
    }

    public function note(string $type): ?string
    {
        $notes = $this->document()['provenance'] ?? [];
        $note = is_array($notes) ? ($notes[$type] ?? null) : null;

        return is_string($note) && trim($note) !== '' ? trim($note) : null;
    }

    public function available(string $type): bool
    {
        return $this->entries($type) !== [];
    }

    public function absence(string $type): ?string
    {
        $message = $this->errors()[$type] ?? null;

        if (! is_string($message)) {
            return null;
        }

        $message = trim($message);

        return $message === '' ? null : $message;
    }

    /**
     * @return array<string, string>
     */
    public function options(string $type): array
    {
        $options = [];

        foreach ($this->entries($type) as $entry) {
            $options[$entry['code']] = $entry['description'];
        }

        return $options;
    }

    /**
     * @param  array<string, list<string>>  $aliases
     */
    public function resolve(string $type, mixed $explicit, mixed $saved, array $aliases): ?string
    {
        $entries = $this->entries($type);

        if ($entries === []) {
            return $this->text($explicit);
        }

        $explicitCode = $this->text($explicit);

        if ($explicitCode !== null && $this->hasCode($entries, $explicitCode)) {
            return $explicitCode;
        }

        $candidates = [];
        $savedText = $this->text($saved);

        if ($savedText !== null) {
            $candidates[] = $savedText;
            $aliasKey = strtolower($savedText);

            foreach ($aliases[$savedText] ?? $aliases[$aliasKey] ?? [] as $alias) {
                $candidates[] = $alias;
            }
        }

        foreach ($candidates as $candidate) {
            $code = $this->match($entries, $candidate);

            if ($code !== null) {
                return $code;
            }
        }

        return null;
    }

    /**
     * @return list<array{code: string, description: string}>
     */
    private function entries(string $type): array
    {
        $lists = $this->lists();
        $entries = $lists[$type] ?? [];

        if (! is_array($entries)) {
            return [];
        }

        $normalised = [];

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $code = $this->text($entry['code'] ?? null);
            $description = $this->text($entry['description'] ?? null);

            if ($code === null || $description === null) {
                continue;
            }

            $normalised[] = ['code' => $code, 'description' => $description];
        }

        return $normalised;
    }

    /**
     * @return array<string, mixed>
     */
    private function lists(): array
    {
        $lists = $this->document()['lists'] ?? [];

        return is_array($lists) ? $lists : [];
    }

    /**
     * @return array<string, string>
     */
    private function errors(): array
    {
        $errors = $this->document()['errors'] ?? [];

        if (! is_array($errors)) {
            return [];
        }

        $messages = [];

        foreach ($errors as $type => $message) {
            if (is_string($type) && is_string($message) && trim($message) !== '') {
                $messages[$type] = trim($message);
            }
        }

        return $messages;
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        $configured = config('integrations.providers.nvt.private_car.enumerations');

        if (is_array($configured)) {
            return ['lists' => $configured, 'errors' => []];
        }

        $path = storage_path('app/private/nvt/mv-enumerations.json');

        if (! is_file($path)) {
            return [];
        }

        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  list<array{code: string, description: string}>  $entries
     */
    private function hasCode(array $entries, string $code): bool
    {
        foreach ($entries as $entry) {
            if (strcasecmp($entry['code'], $code) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{code: string, description: string}>  $entries
     */
    private function match(array $entries, string $candidate): ?string
    {
        $wanted = $this->normalise($candidate);
        $matched = [];

        foreach ($entries as $entry) {
            if (strcasecmp($entry['code'], $candidate) === 0 || $this->normalise($entry['description']) === $wanted) {
                $matched[$entry['code']] = $entry['code'];
            }
        }

        return count($matched) === 1 ? array_values($matched)[0] : null;
    }

    private function normalise(string $value): string
    {
        $value = strtolower($value);
        $value = str_replace(['&', ',', '/', '-'], ' ', $value);
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return trim($value);
    }

    private function affirmative(mixed $value): bool
    {
        return in_array(strtolower($this->text($value) ?? ''), ['y', 'yes', 'true', '1'], true);
    }

    private function negative(mixed $value): bool
    {
        return in_array(strtolower($this->text($value) ?? ''), ['n', 'no', 'false', '0'], true);
    }

    private function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
