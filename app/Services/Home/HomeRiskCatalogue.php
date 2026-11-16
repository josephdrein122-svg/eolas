<?php

namespace App\Services\Home;

/**
 * Shared Home questions for the public journey and the agent workspace.
 * The labels are customer language. They are not Open GI HostedQuotes field names.
 */
class HomeRiskCatalogue
{
    /**
     * @return list<array<string, mixed>>
     */
    public function fields(): array
    {
        $postcode = $this->text('postcode', 'Postcode', 12);
        $postcode['address_lookup'] = true;
        $line1 = $this->text('address_line_1', 'Address line 1', 120);
        $line1['manual_address'] = true;
        $line2 = $this->text('address_line_2', 'Address line 2', 120);
        $line2['manual_address'] = true;
        $city = $this->text('city', 'Town or city', 80);
        $city['manual_address'] = true;
        $claimDetails = $this->area('claim_details', 'Claim details', 2000);
        $claimDetails['show_when'] = ['field' => 'claims', 'value' => 'yes'];

        return [
            $postcode,
            $line1,
            $line2,
            $city,
            $this->area('risk_address', 'Risk address', 500),
            $this->choice('property_type', 'Property type', [
                'House' => 'House',
                'Flat' => 'Flat',
                'Bungalow' => 'Bungalow',
                'Maisonette' => 'Maisonette',
                'Other' => 'Other',
            ]),
            $this->choice('ownership', 'Ownership', [
                'owned' => 'Owned outright',
                'mortgaged' => 'Owned with a mortgage',
                'rented' => 'Rented',
                'other' => 'Other',
            ]),
            $this->choice('occupancy', 'Occupancy', [
                'owner' => 'Owner occupied',
                'let' => 'Let to tenants',
                'unoccupied' => 'Unoccupied',
                'holiday' => 'Holiday home',
                'other' => 'Other',
            ]),
            $this->choice('property_use', 'Property use', [
                'private' => 'Private residence',
                'business' => 'Some business use',
                'other' => 'Other',
            ]),
            $this->choice('construction', 'Wall construction', [
                'brick' => 'Brick',
                'stone' => 'Stone',
                'timber' => 'Timber frame',
                'other' => 'Other',
            ]),
            $this->choice('roof_construction', 'Roof construction', [
                'tile' => 'Tile',
                'slate' => 'Slate',
                'flat' => 'Flat roof',
                'thatch' => 'Thatch',
                'other' => 'Other',
            ]),
            ['name' => 'year_built', 'label' => 'Approximate year built', 'type' => 'number', 'rules' => ['nullable', 'integer', 'min:1600', 'max:'.(now()->year + 1)]],
            ['name' => 'bedrooms', 'label' => 'Bedrooms', 'type' => 'number', 'rules' => ['nullable', 'integer', 'min:0', 'max:20']],
            $this->choice('buildings_cover', 'Buildings cover', ['yes' => 'Yes', 'no' => 'No']),
            $this->choice('contents_cover', 'Contents cover', ['yes' => 'Yes', 'no' => 'No']),
            ['name' => 'buildings_sum', 'label' => 'Rebuilding sum insured (£)', 'type' => 'text', 'rules' => ['nullable', 'numeric', 'min:0', 'max:10000000']],
            ['name' => 'contents_sum', 'label' => 'Contents sum insured (£)', 'type' => 'text', 'rules' => ['nullable', 'numeric', 'min:0', 'max:10000000']],
            $this->area('specified_possessions', 'Specified possessions', 2000),
            $this->area('security', 'Security', 2000),
            $this->choice('claims', 'Previous claims', ['no' => 'No', 'yes' => 'Yes']),
            $claimDetails,
            $this->choice('flood', 'Flood, or an area with a known flood history', ['no' => 'No', 'yes' => 'Yes']),
            $this->choice('subsidence', 'Subsidence, heave, landslip or structural movement', ['no' => 'No', 'yes' => 'Yes']),
            $this->text('previous_insurer', 'Previous insurer', 120),
            ['name' => 'inception_date', 'label' => 'Cover start date', 'type' => 'date', 'rules' => ['nullable', 'date']],
            $this->area('disclosures', 'Underwriting disclosures', 4000),
        ];
    }

    /**
     * @return array<string, array{label: string, names: list<string>}>
     */
    public function sections(): array
    {
        return [
            'property' => [
                'label' => 'Property',
                'names' => [
                    'postcode', 'address_line_1', 'address_line_2', 'city', 'risk_address',
                    'property_type', 'ownership', 'occupancy', 'property_use', 'construction',
                    'roof_construction', 'year_built', 'bedrooms',
                ],
            ],
            'cover' => [
                'label' => 'Cover',
                'names' => [
                    'buildings_cover', 'contents_cover', 'buildings_sum', 'contents_sum',
                    'specified_possessions', 'security',
                ],
            ],
            'history' => [
                'label' => 'History',
                'names' => [
                    'claims', 'claim_details', 'flood', 'subsidence', 'previous_insurer',
                    'inception_date', 'disclosures',
                ],
            ],
        ];
    }

    /**
     * @param  array<string, string>  $options
     * @return array{name: string, label: string, type: string, rules: list<string>, options: array<string, string>}
     */
    private function choice(string $name, string $label, array $options): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'type' => 'select',
            'rules' => ['nullable', 'in:'.implode(',', array_keys($options))],
            'options' => $options,
        ];
    }

    /**
     * @return array{name: string, label: string, type: string, rules: list<string>}
     */
    private function text(string $name, string $label, int $max): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'type' => 'text',
            'rules' => ['nullable', 'string', 'max:'.$max],
        ];
    }

    /**
     * @return array{name: string, label: string, type: string, rules: list<string>}
     */
    private function area(string $name, string $label, int $max): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'type' => 'textarea',
            'rules' => ['nullable', 'string', 'max:'.$max],
        ];
    }
}
