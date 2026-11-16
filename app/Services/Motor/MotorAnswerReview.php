<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Models\Brand;

/**
 * Compares saved Private Car wording with a retrieved field list.
 * A proposed row is for review. It is not written onto an existing quotation.
 */
class MotorAnswerReview
{
    public function __construct(
        private MotorRiskCatalogue $catalogue,
        private HostedQuotesEnumerationService $enumerations,
    ) {}

    /**
     * @return list<array{question: string, stored: string, eolas: string, open_gi: string, abi_code: string, equivalent: string, verified: string, confirmation: string}>
     */
    public function rows(Brand $brand): array
    {
        $rows = [];

        foreach ($this->catalogue->fields('private_car') as $field) {
            $options = $field['options'] ?? null;

            if (! is_array($options)) {
                continue;
            }

            $path = is_string($field['xml_path'] ?? null) ? $field['xml_path'] : '';
            $values = $path === '' ? [] : $this->enumerations->providerFieldValues($brand, 'Motor', $path);

            foreach ($options as $label) {
                $rows[] = $this->classify((string) $field['label'], (string) $field['name'], (string) $label, $path, $values);
            }
        }

        return $rows;
    }

    /**
     * @param  list<array{vt: string, vt_code: string, vt_description: string, abi_code: string, abi_description: string}>  $values
     * @return array{question: string, stored: string, eolas: string, open_gi: string, abi_code: string, equivalent: string, verified: string, confirmation: string}
     */
    private function classify(string $question, string $stored, string $label, string $path, array $values): array
    {
        if ($path === '' || $values === []) {
            return $this->row($question, $stored, $label, '', '', 'No', 'No', 'Yes');
        }

        $exact = $this->matching($values, $label);

        if (count($exact) === 1) {
            return $this->fromValue($question, $stored, $label, $exact[0], 'Yes', 'Yes', 'Existing answers only');
        }

        $proposed = $this->proposals()[$stored.'|'.$label] ?? null;

        if (is_string($proposed)) {
            $matched = $this->matching($values, $proposed);

            if (count($matched) === 1) {
                return $this->fromValue($question, $stored, $label, $matched[0], 'Proposed', 'No', 'Yes');
            }
        }

        $normalised = $this->matchingNormalised($values, $label);

        if (count($normalised) === 1) {
            return $this->fromValue($question, $stored, $label, $normalised[0], 'Proposed', 'No', 'Yes');
        }

        return $this->row($question, $stored, $label, '', '', 'No', 'No', 'Yes');
    }

    /**
     * Descriptions that are close to a stored Open GI value and still need a person to accept them.
     *
     * @return array<string, string>
     */
    private function proposals(): array
    {
        return [
            'overnight_parking|Driveway' => 'Parked on Drive',
            'overnight_parking|Garage' => 'Garaged',
            'owner|Policyholder' => 'Proposer',
            'keeper|Policyholder' => 'Proposer',
            'owner|Leasing company' => 'Vehicle Leasing Company',
            'keeper|Leasing company' => 'Vehicle Leasing Company',
            'fuel|Electric' => 'Electricity',
            'employment_status|Homemaker' => 'Household Duties',
            'cover_type|Third party only' => 'Third Party',
        ];
    }

    /**
     * @param  list<array{vt: string, vt_code: string, vt_description: string, abi_code: string, abi_description: string}>  $values
     * @return list<array{vt: string, vt_code: string, vt_description: string, abi_code: string, abi_description: string}>
     */
    private function matching(array $values, string $label): array
    {
        return array_values(array_filter(
            $values,
            fn (array $value): bool => $value['abi_code'] !== '' && ($value['vt_description'] === $label || $value['abi_description'] === $label),
        ));
    }

    /**
     * @param  list<array{vt: string, vt_code: string, vt_description: string, abi_code: string, abi_description: string}>  $values
     * @return list<array{vt: string, vt_code: string, vt_description: string, abi_code: string, abi_description: string}>
     */
    private function matchingNormalised(array $values, string $label): array
    {
        $wanted = $this->normalise($label);

        if ($wanted === '') {
            return [];
        }

        return array_values(array_filter(
            $values,
            fn (array $value): bool => $value['abi_code'] !== '' && ($this->normalise($value['vt_description']) === $wanted || $this->normalise($value['abi_description']) === $wanted),
        ));
    }

    private function normalise(string $value): string
    {
        $value = mb_strtolower(str_replace(['-', '/', ','], ' ', $value));
        $value = preg_replace('/[^a-z0-9 ]/', '', $value) ?? '';

        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }

    /**
     * @param  array{vt: string, vt_code: string, vt_description: string, abi_code: string, abi_description: string}  $value
     * @return array{question: string, stored: string, eolas: string, open_gi: string, abi_code: string, equivalent: string, verified: string, confirmation: string}
     */
    private function fromValue(string $question, string $stored, string $label, array $value, string $equivalent, string $verified, string $confirmation): array
    {
        $openGi = $value['vt_description'];

        if ($value['abi_description'] !== '' && $value['abi_description'] !== $value['vt_description']) {
            $openGi .= ' · '.$value['abi_description'];
        }

        return $this->row($question, $stored, $label, $openGi, $value['abi_code'], $equivalent, $verified, $confirmation);
    }

    /**
     * @return array{question: string, stored: string, eolas: string, open_gi: string, abi_code: string, equivalent: string, verified: string, confirmation: string}
     */
    private function row(string $question, string $stored, string $label, string $openGi, string $abiCode, string $equivalent, string $verified, string $confirmation): array
    {
        return [
            'question' => $question,
            'stored' => $stored,
            'eolas' => $label,
            'open_gi' => $openGi,
            'abi_code' => $abiCode,
            'equivalent' => $equivalent,
            'verified' => $verified,
            'confirmation' => $confirmation,
        ];
    }
}
