<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\Nvt\PrivateCarNvtLists;
use App\Models\Brand;

/**
 * Replaces a draft choice with cached Open GI values only when that list has values.
 */
class MotorListOptions
{
    /**
     * NVT list names retrieved for product MV. An empty retrieved list is not replaced with an Open GI list.
     *
     * @var array<string, string>
     */
    private const NVT_LISTS = [
        'cover_type' => 'CoverType',
        'licence_type' => 'LicenceType',
        'usage' => 'Usage',
        'keeper' => 'Keeper',
        'owner' => 'Owner',
        'overnight_parking' => 'VehicleKeptNight',
        'daytime_parking' => 'VehicleKeptDay',
        'occupation' => 'MainOccupation',
        'employment_status' => 'MainEmploymentCategory',
        'employers_business' => 'MainEmployment',
        'gender' => 'Sex',
        'title' => 'Title',
        'marital_status' => 'MaritalStatus',
        'homeowner' => 'HomeOwner',
        'driver_usage_frequency' => 'DriverUsageFrequency',
    ];

    public function __construct(
        private HostedQuotesEnumerationService $enumerations,
        private MotorRiskCatalogue $catalogue,
        private PrivateCarProvider $providers,
        private PrivateCarNvtLists $nvtLists,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $fields
     */
    public function preload(Brand $brand, array $fields): void
    {
        $names = [];
        $paths = [];

        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }

            if (is_string($field['ogi_list'] ?? null) && $field['ogi_list'] !== '') {
                $names[] = $field['ogi_list'];
            }

            if (is_string($field['xml_path'] ?? null) && $field['xml_path'] !== '' && $field['xml_path'] !== 'None') {
                $paths[] = $field['xml_path'];
            }
        }

        $this->enumerations->preloadProviderLists($brand, 'Motor', $names, $paths);
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    public function apply(Brand $brand, array $field): array
    {
        if ($this->providers->questions($brand) === 'nvt') {
            return $this->applyNvt($field);
        }

        $list = $field['ogi_list'] ?? null;
        $path = is_string($field['xml_path'] ?? null) ? $field['xml_path'] : '';
        $fieldOptions = $path !== '' ? $this->enumerations->providerFieldOptions($brand, 'Motor', $path) : [];

        if ($fieldOptions !== []) {
            $rules = array_values(array_filter(
                is_array($field['rules'] ?? null) ? $field['rules'] : [],
                fn (mixed $rule): bool => is_string($rule) && ! str_starts_with($rule, 'in:'),
            ));
            $rules[] = 'in:'.implode(',', array_keys($fieldOptions));
            $field['type'] = 'select';
            $field['options'] = $fieldOptions;
            $field['rules'] = $rules;
            $field['help'] = '';
            $field['searchable'] = count($fieldOptions) >= 12;
            $field['verified_list'] = true;
            $field['field_list'] = true;
            $field['option_details'] = $this->fieldDetails($brand, $path, $fieldOptions);
            $affirmative = $this->enumerations->fieldAffirmativeCode($brand, 'Motor', $path);

            if ($affirmative !== null && is_array($field['show_when'] ?? null) && ($field['show_when']['value'] ?? null) === 'yes') {
                $field['show_when']['value'] = $affirmative;
            }

            unset($field['provider_unverified'], $field['provider_unavailable']);

            return $field;
        }

        if (! is_string($list) || $list === '') {
            if (($field['requires_provider_field'] ?? false) === true) {
                $field['type'] = 'select';
                $field['options'] = [];
                $field['help'] = 'This choice is not available until the insurer list is configured.';
                $field['configuration_required'] = true;
            }

            return $field;
        }

        $options = $this->enumerations->providerOptions($brand, 'Motor', $list);

        if ($options === []) {
            if (($field['requires_provider_field'] ?? false) === true) {
                $field['type'] = 'select';
                $field['options'] = [];
                $field['help'] = 'This choice is not available until the insurer list is configured.';
                $field['configuration_required'] = true;
            }

            return $field;
        }

        $rules = array_values(array_filter(
            is_array($field['rules'] ?? null) ? $field['rules'] : [],
            fn (mixed $rule): bool => is_string($rule) && ! str_starts_with($rule, 'in:'),
        ));
        $rules[] = 'in:'.implode(',', array_keys($options));
        $field['type'] = 'select';
        $field['options'] = $options;
        $field['rules'] = $rules;
        $field['help'] = '';
        $field['searchable'] = count($options) >= 12;
        $field['verified_list'] = true;
        $field['option_details'] = $this->listDetails($brand, $list, $options);
        unset($field['provider_unverified'], $field['provider_unavailable']);

        return $field;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private function applyNvt(array $field): array
    {
        $name = is_string($field['name'] ?? null) ? $field['name'] : '';
        $type = self::NVT_LISTS[$name] ?? null;

        if ($type === null) {
            return $field;
        }

        $options = $this->nvtLists->options($type);
        $documentedOwner = false;

        if ($options === [] && $type === 'Owner') {
            $options = $this->nvtLists->options('Keeper');
            $documentedOwner = $options !== [];
        }

        if ($options === []) {
            $field['help'] = $type === 'VehicleKeptDay'
                ? 'NVT does not publish a daytime location list for Private Car. This answer is saved and is not included in the rating request.'
                : 'NVT did not return values for this question. The answer is saved and is not sent as an NVT code.';

            return $field;
        }

        $rules = array_values(array_filter(
            is_array($field['rules'] ?? null) ? $field['rules'] : [],
            fn (mixed $rule): bool => is_string($rule) && ! str_starts_with($rule, 'in:'),
        ));
        $rules[] = 'in:'.implode(',', array_keys($options));
        $field['type'] = 'select';
        $field['options'] = $options;
        $field['rules'] = $rules;
        $note = $this->nvtLists->note($type);
        $field['help'] = $note ?? ($documentedOwner
            ? 'NVT does not publish an Owner list. These labels are the retrieved Keeper list. The accepted quotation used P for the proposer.'
            : 'Values come from the retrieved NVT list.');
        $field['searchable'] = count($options) >= 12;
        $field['verified_list'] = true;
        $field['nvt_list'] = true;
        $field['nvt_type'] = $type;
        unset($field['provider_unverified'], $field['provider_unavailable']);

        return $field;
    }

    /**
     * @param  array<string, string>  $options
     * @return array<string, array{vt_code: string, vt_description: string, abi_code: string, abi_description: string}>
     */
    private function fieldDetails(Brand $brand, string $path, array $options): array
    {
        $details = [];

        foreach ($this->enumerations->providerFieldValues($brand, 'Motor', $path) as $row) {
            $code = (string) ($row['abi_code'] ?? '');

            if ($code !== '' && array_key_exists($code, $options)) {
                $details[$code] = $this->detail($row);
            }
        }

        return $details;
    }

    /**
     * @param  array<string, string>  $options
     * @return array<string, array{vt_code: string, vt_description: string, abi_code: string, abi_description: string}>
     */
    private function listDetails(Brand $brand, string $list, array $options): array
    {
        $details = [];

        foreach ($this->enumerations->providerSummary($brand, 'Motor', $list)['values'] as $row) {
            $code = ($row['abi_code'] ?? '') !== '' ? (string) $row['abi_code'] : (string) ($row['vt_code'] ?? '');

            if ($code !== '' && array_key_exists($code, $options)) {
                $details[$code] = $this->detail($row);
            }
        }

        return $details;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{vt_code: string, vt_description: string, abi_code: string, abi_description: string}
     */
    private function detail(array $row): array
    {
        return [
            'vt_code' => (string) ($row['vt_code'] ?? ''),
            'vt_description' => (string) ($row['vt_description'] ?? ''),
            'abi_code' => (string) ($row['abi_code'] ?? ''),
            'abi_description' => (string) ($row['abi_description'] ?? ''),
        ];
    }

    /**
     * Keep a previously saved answer when it is not one of the verified values and the form did not choose a replacement.
     *
     * @param  array<string, mixed>  $previous
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    public function keepStored(Brand $brand, array $previous, array $incoming): array
    {
        $needed = [];

        foreach ($this->catalogue->fields('private_car') as $field) {
            $name = $field['name'];
            $next = $incoming[$name] ?? null;
            $prior = $previous[$name] ?? null;
            $blank = $next === null || (is_string($next) && trim($next) === '');

            if ($blank && is_string($prior) && trim($prior) !== '') {
                $needed[] = $field;
            }
        }

        $this->preload($brand, $needed);

        foreach ($needed as $field) {
            $applied = $this->apply($brand, $field);

            if (($applied['verified_list'] ?? false) !== true) {
                continue;
            }

            $name = $field['name'];
            $prior = $previous[$name] ?? null;

            if (is_string($prior) && ! array_key_exists($prior, $applied['options'])) {
                $incoming[$name] = $prior;
            }
        }

        return $incoming;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $previous
     * @return array<string, array{code: ?string, label: string, list: ?string, provider_code: bool, vt?: string, vt_code?: string, vt_description?: string, abi_code?: string, abi_description?: string}>
     */
    public function selections(Brand $brand, array $values, array $previous = []): array
    {
        $selected = [];
        $needed = [];

        foreach ($this->catalogue->fields('private_car') as $field) {
            $value = $values[$field['name']] ?? null;

            if (! is_string($value) || $value === '') {
                continue;
            }

            $prior = $previous[$field['name']] ?? null;

            if (is_array($prior) && ($prior['code'] ?? null) === $value && ($prior['label'] ?? '') !== '') {
                $selected[$field['name']] = $prior;

                continue;
            }

            $needed[] = $field;
        }

        $this->preload($brand, $needed);

        foreach ($needed as $field) {
            $field = $this->apply($brand, $field);
            $value = $values[$field['name']] ?? null;

            if (! is_string($value) || $value === '' || ! isset($field['options'][$value])) {
                continue;
            }

            $verified = ($field['verified_list'] ?? false) === true;
            $entry = [
                'code' => $verified ? $value : null,
                'label' => (string) $field['options'][$value],
                'list' => is_string($field['ogi_list'] ?? null) ? $field['ogi_list'] : null,
                'provider_code' => $verified,
            ];

            $identifiers = null;

            if (($field['nvt_list'] ?? false) === true) {
                $entry['nvt_code'] = $value;
                $entry['provider_code'] = true;
                $entry['list'] = is_string($field['nvt_type'] ?? null) ? $field['nvt_type'] : null;
                $selected[$field['name']] = $entry;

                continue;
            }

            if ($verified && ($field['field_list'] ?? false) === true && is_string($field['xml_path'] ?? null)) {
                $identifiers = $this->enumerations->providerFieldIdentifiers($brand, 'Motor', $field['xml_path'], $value);
            } elseif ($verified && is_string($field['ogi_list'] ?? null)) {
                $identifiers = $this->enumerations->providerIdentifiers($brand, 'Motor', $field['ogi_list'], $value);
            }

            if ($identifiers !== null) {
                $entry['vt'] = $identifiers['vt'];
                $entry['vt_code'] = $identifiers['vt_code'];
                $entry['vt_description'] = $identifiers['vt_description'];
                $entry['abi_code'] = $identifiers['abi_code'];
                $entry['abi_description'] = $identifiers['abi_description'];
            }

            $selected[$field['name']] = $entry;
        }

        return $selected;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    public function definition(Brand $brand, array $definition): array
    {
        foreach ($definition['steps'] ?? [] as $key => $step) {
            if (! is_array($step) || ! is_array($step['fields'] ?? null)) {
                continue;
            }

            $stepFields = array_values(array_filter($step['fields'], fn (mixed $field): bool => is_array($field)));
            $this->preload($brand, $stepFields);
            $definition['steps'][$key]['fields'] = array_values(array_filter(array_map(
                fn (mixed $field): mixed => is_array($field) ? $this->apply($brand, $field) : $field,
                $step['fields'],
            ), fn (mixed $field): bool => ! is_array($field) || ($field['requires_provider_field'] ?? false) !== true || ($field['field_list'] ?? false) === true || ($field['verified_list'] ?? false) === true || ($field['configuration_required'] ?? false) === true));
        }

        return $definition;
    }
}
