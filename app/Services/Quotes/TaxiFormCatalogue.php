<?php

namespace App\Services\Quotes;

use App\Integrations\Nvt\NvtClient;

/**
 * Replaces taxi text answers with coded lists only after NVT returns them.
 */
class TaxiFormCatalogue
{
    public function __construct(private NvtClient $nvt) {}

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    public function apply(array $definition, string $stepKey): array
    {
        if (! (bool) config('integrations.providers.nvt.enabled', false)) {
            return $definition;
        }

        $fields = [
            'cover' => [
                'cover_required' => 'CoverType',
                'usage' => 'Usage',
                'ncb_earned_on' => 'NCBType',
                'keeper' => 'Keeper',
                'kept_overnight' => 'VehicleKeptNight',
                'kept_day' => 'VehicleKeptNight',
                'owner' => 'Keeper',
            ],
            'about' => [
                'marital_status' => 'MaritalStatus',
                'occupation' => 'MainEmploymentCategory',
                'occupation_code' => 'Occupation',
                'employment_code' => 'Employer',
                'legal_type' => 'CompanyType',
            ],
            'licence' => [
                'licence_type' => 'LicenceType',
                'qualification_details' => 'QualificationCode',
            ],
        ];

        $map = $fields[$stepKey] ?? [];

        if ($stepKey === 'cover') {
            $map['licensing_authority'] = 'TaxiLicenceAuth';
        }

        if ($map === []) {
            return $definition;
        }

        $responses = $this->nvt->enumerations(array_values($map));

        foreach ($map as $name => $type) {
            $definition = $this->replace($definition, $stepKey, $name, $responses[$type] ?? []);
        }

        return $definition;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function replace(array $definition, string $stepKey, string $name, array $response): array
    {
        $options = [];

        foreach ($response['enumerations'] ?? [] as $item) {
            if (is_array($item) && isset($item['code'], $item['description'])) {
                $options[(string) $item['code']] = (string) $item['description'];
            }
        }

        if ($options === [] || ! isset($definition['steps'][$stepKey]['fields'])) {
            return $definition;
        }

        foreach ($definition['steps'][$stepKey]['fields'] as $index => $field) {
            if (($field['name'] ?? null) !== $name) {
                continue;
            }

            $showWhen = $field['show_when'] ?? null;
            $rules = is_array($showWhen) && isset($showWhen['field'], $showWhen['value'])
                ? ['required_if:'.$showWhen['field'].','.$showWhen['value'], 'nullable', 'string', 'max:120']
                : ['required', 'string', 'max:120'];
            $definition['steps'][$stepKey]['fields'][$index]['type'] = 'select';
            $definition['steps'][$stepKey]['fields'][$index]['options'] = $options;
            $definition['steps'][$stepKey]['fields'][$index]['rules'] = $rules;
            $definition['steps'][$stepKey]['fields'][$index]['complete_rules'] = $rules;
            unset($definition['steps'][$stepKey]['fields'][$index]['provider_unverified']);

            if (in_array($name, ['kept_day', 'owner', 'legal_type', 'occupation_code', 'employment_code'], true)) {
                $definition['steps'][$stepKey]['fields'][$index]['help'] = '';
            }

            $shortcut = $this->codeShortcut($name, $options);

            if ($shortcut !== null) {
                $definition['steps'][$stepKey]['fields'][$index]['code_shortcut'] = $shortcut;
            }
        }

        return $definition;
    }

    /**
     * @param  array<string, string>  $options
     * @return array{code: string, label: string}|null
     */
    private function codeShortcut(string $name, array $options): ?array
    {
        $wanted = match ($name) {
            'occupation_code' => ['code' => 'D34', 'label' => 'Taxi Driver'],
            'employment_code' => ['code' => '703', 'label' => 'Taxi Service'],
            default => null,
        };

        if ($wanted === null) {
            return null;
        }

        if (isset($options[$wanted['code']]) && strcasecmp((string) $options[$wanted['code']], $wanted['label']) === 0) {
            return $wanted;
        }

        foreach ($options as $code => $label) {
            if (strcasecmp((string) $label, $wanted['label']) === 0) {
                return ['code' => (string) $code, 'label' => $wanted['label']];
            }
        }

        return null;
    }
}
