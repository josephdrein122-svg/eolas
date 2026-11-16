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
            ],
            'about' => [
                'marital_status' => 'MaritalStatus',
                'occupation' => 'MainEmploymentCategory',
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

            $definition['steps'][$stepKey]['fields'][$index]['type'] = 'select';
            $definition['steps'][$stepKey]['fields'][$index]['options'] = $options;
            $showWhen = $field['show_when'] ?? null;
            $definition['steps'][$stepKey]['fields'][$index]['rules'] = is_array($showWhen) && isset($showWhen['field'], $showWhen['value'])
                ? ['required_if:'.$showWhen['field'].','.$showWhen['value'], 'nullable', 'string', 'max:120']
                : ['required', 'string', 'max:120'];
        }

        return $definition;
    }
}
