<?php

namespace App\Integrations\OpenGi;

/**
 * Value tables returned by Hosted eQuotes getList without a broker reference.
 * Codes keep the capitalisation Open GI returned. They are not NVT codes.
 */
class OpenGiConfirmedLists
{
    /**
     * @return list<array{vt_code: string, description: string}>
     */
    public function rows(string $listName): array
    {
        $rows = match ($listName) {
            'QR47' => [
                ['C', 'Cabriolet'], ['o', 'Coupe'], ['E', 'Estate'], ['H', 'Hatchback'],
                ['M', "M'Caravan"], ['P', 'Pickup'], ['S', 'Saloon'], ['T', 'Tipper'], ['V', 'Van'],
            ],
            'UQR33' => [
                ['CB', 'Car Barn'], ['CP', 'Car Park'], ['C', 'Carport'], ['G', 'Garaged'],
                ['Ko3P', 'Kept on 3rdParty'], ['LB', 'Locked Building'], ['Lc', 'Locked Compound'],
                ['d', 'Parked on Drive'], ['PGS', 'PP-Gated/Secure'], ['PPU', 'PP-Unsecure'],
                ['P', 'Private Property'], ['R', 'Public Road'], ['RPG', 'RP-Gated/secure'],
                ['RPN', 'RP-Not Secure'], ['UB', 'UnlockedBuilding'], ['Uc', 'UnlockedCompound'],
            ],
            'UQR30' => [
                ['C', 'Comprehensive'], ['O', 'TP Only'], ['T', 'TPFT'],
            ],
            'UQR32' => [
                ['D', 'Diesel'], ['E', 'Elec.'], ['H', 'Hydrgn'], ['G', 'LPG'], ['P', 'Petrol'],
            ],
            'UQR07' => [
                ['CoA', 'Club or Assoc'], ['C', 'Company Director'], ['Ctor', 'Contractor'],
                ['Dir', 'Director'], ['D', 'Disability'], ['E', 'Employed'], ['ET', 'Employed Temp'],
                ['Fa', 'Finance Assisted'], ['F', 'Full Time Carer'], ['Gov', 'Government'],
                ['H', 'Household Duties'], ['IM', "Independ't Means"], ['Pop', 'Proprietor/Ptnr'],
                ['R', 'Retired'], ['S', 'Self Employed'], ['St', 'Student'], ['U', 'Unemployed'],
                ['V', 'Voluntary Work'],
            ],
            'UQR17' => [
                ['CP', 'Civil - Partner'], ['D', 'Divorced'], ['E', 'Estranged'],
                ['C', "L-w-Ptnr(C'Law)"], ['M', 'Married'], ['P', 'Partnered'],
                ['Sp', 'Separated'], ['S', 'Single'], ['W', 'Widowed'],
            ],
            default => [],
        };

        return array_map(fn (array $row): array => [
            'vt_code' => $row[0],
            'description' => $row[1],
        ], $rows);
    }

    /**
     * One confirmed meaning. More than one body style in the same description returns nothing.
     */
    public function alias(string $listName, string $value): ?string
    {
        $normalised = $this->normalise($value);

        if ($normalised === '') {
            return null;
        }

        if ($listName === 'QR47') {
            $matched = [];

            foreach ([
                'motor caravan' => 'M',
                'm caravan' => 'M',
                'cabriolet' => 'C',
                'hatchback' => 'H',
                'saloon' => 'S',
                'estate' => 'E',
                'pickup' => 'P',
                'tipper' => 'T',
                'coupe' => 'o',
                'van' => 'V',
            ] as $style => $code) {
                if (preg_match('/(?:^| )'.preg_quote($style, '/').'(?: |$)/', $normalised) === 1) {
                    $matched[$code] = $code;
                }
            }

            return count($matched) === 1 ? array_values($matched)[0] : null;
        }

        return match ($listName) {
            'UQR33' => match ($normalised) {
                'driveway', 'parked on drive', 'parked on driveway' => 'd',
                default => null,
            },
            'UQR30' => match ($normalised) {
                'comprehensive', 'comp' => 'C',
                'tp only', 'third party only' => 'O',
                'tpft', 'third party fire and theft' => 'T',
                default => null,
            },
            'UQR32' => match ($normalised) {
                'diesel' => 'D',
                'petrol' => 'P',
                'electric', 'elec' => 'E',
                'lpg' => 'G',
                'hydrogen', 'hydrgn' => 'H',
                default => null,
            },
            default => null,
        };
    }

    private function normalise(string $value): string
    {
        $value = mb_strtolower($value);
        $value = str_replace(['’', "'"], '', $value);
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? $value;

        return trim($value);
    }
}
