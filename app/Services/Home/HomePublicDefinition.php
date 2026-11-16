<?php

namespace App\Services\Home;

/**
 * Public Home questions taken from the shared catalogue.
 * Reaching the last step saves the risk. It does not request a premium.
 */
class HomePublicDefinition
{
    public function __construct(private HomeRiskCatalogue $catalogue) {}

    /**
     * @return array<string, mixed>
     */
    public function definition(string $brandName): array
    {
        return [
            'name' => 'Home Insurance',
            'description' => 'Answer the property questions online. An insurer price is not available until Open GI rating is connected.',
            'icon' => 'home',
            'enabled' => true,
            'outcome' => 'enquire',
            'notice' => $brandName.' saves this Home quotation in Eòlas. Open GI rating is not connected, so no premium is calculated and no cover is issued.',
            'steps' => [
                'property' => [
                    'label' => 'Property',
                    'intro' => 'These are the same property questions an agent uses. Search the postcode, or enter the address yourself.',
                    'fields' => $this->fields([
                        'postcode', 'address_line_1', 'address_line_2', 'city', 'risk_address',
                        'property_type', 'ownership', 'occupancy', 'property_use', 'construction',
                        'roof_construction', 'year_built', 'bedrooms',
                    ], ['postcode', 'address_line_1', 'city', 'property_type', 'ownership', 'occupancy']),
                ],
                'cover' => [
                    'label' => 'Cover',
                    'intro' => 'Say what you want to cover. The sums are saved and are not priced.',
                    'fields' => $this->fields([
                        'buildings_cover', 'contents_cover', 'buildings_sum', 'contents_sum',
                        'specified_possessions', 'security',
                    ], ['buildings_cover', 'contents_cover']),
                ],
                'history' => [
                    'label' => 'History',
                    'intro' => 'Claims, flood and subsidence are saved for an agent. They are not sent to an insurer.',
                    'fields' => $this->fields([
                        'claims', 'claim_details', 'flood', 'subsidence', 'previous_insurer',
                        'inception_date', 'disclosures',
                    ], ['claims', 'flood', 'subsidence', 'inception_date']),
                ],
                'about' => [
                    'label' => 'About you',
                    'intro' => 'We use this to save the quotation against the right customer.',
                    'creates_customer' => true,
                    'fields' => [
                        ['name' => 'first_name', 'label' => 'First name', 'type' => 'text', 'rules' => ['required', 'string', 'max:80']],
                        ['name' => 'last_name', 'label' => 'Last name', 'type' => 'text', 'rules' => ['required', 'string', 'max:80']],
                        ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'rules' => ['required', 'email', 'max:150']],
                        ['name' => 'phone', 'label' => 'Telephone', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:30']],
                    ],
                ],
                'saved' => [
                    'label' => 'What happens next',
                    'fields' => [],
                ],
            ],
        ];
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $required
     * @return list<array<string, mixed>>
     */
    private function fields(array $names, array $required): array
    {
        $byName = [];

        foreach ($this->catalogue->fields() as $field) {
            $byName[$field['name']] = $field;
        }

        $fields = [];

        foreach ($names as $name) {
            $field = $byName[$name];

            if (in_array($name, $required, true)) {
                $field['rules'] = array_values(array_filter(
                    $field['rules'],
                    fn (string $rule): bool => $rule !== 'nullable',
                ));
                array_unshift($field['rules'], 'required');
            }

            $fields[] = $field;
        }

        return $fields;
    }
}
