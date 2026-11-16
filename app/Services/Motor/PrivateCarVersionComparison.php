<?php

namespace App\Services\Motor;

use App\Models\Quotation;
use App\Models\QuoteVersion;

/**
 * Compares stored Private Car answers between quote versions. It does not call an insurer.
 */
class PrivateCarVersionComparison
{
    public function __construct(private MotorRiskCatalogue $catalogue) {}

    /**
     * @return array{original_version: int|null, revised_version: int|null, rows: list<array{label: string, original: string, revised: string, changed: bool}>}
     */
    public function between(Quotation $quotation): array
    {
        $versions = $quotation->versions()->reorder()->orderBy('version_number')->get();
        $original = $versions->first();
        $revised = $versions->last();

        if (! $original instanceof QuoteVersion || ! $revised instanceof QuoteVersion) {
            return [
                'original_version' => null,
                'revised_version' => null,
                'rows' => [],
            ];
        }

        $originalProfile = MotorRiskProfile::fromProposal('private_car', $original->proposal_data ?? []);
        $revisedProfile = MotorRiskProfile::fromProposal('private_car', $revised->proposal_data ?? []);
        $rows = [];

        foreach ($this->catalogue->fields('private_car') as $field) {
            $name = $field['name'];
            $left = $originalProfile->display($name, $this->catalogue);
            $right = $revisedProfile->display($name, $this->catalogue);
            $rows[] = [
                'label' => $field['label'],
                'original' => $left,
                'revised' => $right,
                'changed' => $left !== $right,
            ];
        }

        $leftDrivers = $this->drivers($originalProfile);
        $rightDrivers = $this->drivers($revisedProfile);
        $rows[] = [
            'label' => 'Additional drivers',
            'original' => $leftDrivers,
            'revised' => $rightDrivers,
            'changed' => $leftDrivers !== $rightDrivers,
        ];

        return [
            'original_version' => $original->version_number,
            'revised_version' => $revised->version_number,
            'rows' => $rows,
        ];
    }

    private function drivers(MotorRiskProfile $profile): string
    {
        if ($profile->additionalDrivers === []) {
            return 'None recorded';
        }

        $lines = [];

        foreach ($profile->additionalDrivers as $index => $driver) {
            $name = $driver['name'] !== '' ? $driver['name'] : 'Name not recorded';
            $date = $driver['date_of_birth'] !== '' ? $driver['date_of_birth'] : 'date of birth not recorded';
            $lines[] = 'Driver '.($index + 1).': '.$name.' ('.$date.')';
        }

        return implode('; ', $lines);
    }
}
