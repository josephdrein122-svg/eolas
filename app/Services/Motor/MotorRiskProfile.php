<?php

namespace App\Services\Motor;

readonly class MotorRiskProfile
{
    /**
     * @param  array<string, mixed>  $values
     * @param  list<array{name: string, first_name?: string, surname?: string, date_of_birth: string}>  $additionalDrivers
     */
    public function __construct(
        public string $productCode,
        public array $values,
        public array $additionalDrivers,
        public ?string $additionalDriverChoice = null,
    ) {}

    /**
     * @param  array<string, mixed>  $proposal
     */
    public static function fromProposal(string $productCode, array $proposal): self
    {
        $risk = is_array($proposal['motor_risk'] ?? null) ? $proposal['motor_risk'] : [];
        $values = is_array($risk['values'] ?? null) ? $risk['values'] : [];
        $drivers = [];

        foreach (is_array($risk['additional_drivers'] ?? null) ? $risk['additional_drivers'] : [] as $driver) {
            if (! is_array($driver)) {
                continue;
            }

            $drivers[] = [
                'name' => (string) ($driver['name'] ?? ''),
                'first_name' => (string) ($driver['first_name'] ?? ''),
                'surname' => (string) ($driver['surname'] ?? ''),
                'date_of_birth' => (string) ($driver['date_of_birth'] ?? ''),
            ];
        }

        $choice = $risk['additional_driver_choice'] ?? null;

        return new self($productCode, $values, $drivers, is_string($choice) && in_array($choice, ['yes', 'no'], true) ? $choice : null);
    }

    /**
     * @return array{filled: int, total: int}
     */
    public function completeness(MotorRiskCatalogue $catalogue): array
    {
        $fields = array_values(array_filter(
            $catalogue->fields($this->productCode),
            fn (array $field): bool => ($field['requires_provider_field'] ?? false) !== true,
        ));
        $filled = 0;

        foreach ($fields as $field) {
            $value = $this->values[$field['name']] ?? null;

            if ($value !== null && $value !== '') {
                $filled++;
            }
        }

        return ['filled' => $filled, 'total' => count($fields)];
    }

    public function display(string $name, MotorRiskCatalogue $catalogue): string
    {
        $value = $this->values[$name] ?? null;

        if ($value === null || $value === '') {
            return 'Not recorded';
        }

        if ($name === 'sporting_profession' && strtolower((string) $value) === 'other') {
            $detail = trim((string) ($this->values['sporting_profession_other'] ?? ''));

            return $detail !== '' ? $detail : 'Other';
        }

        foreach ($catalogue->fields($this->productCode) as $field) {
            if ($field['name'] === $name && isset($field['options'][$value])) {
                return $field['options'][$value];
            }
        }

        return (string) $value;
    }
}
