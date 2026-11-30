<?php

namespace App\Services\Quotes;

use App\Models\Brand;
use App\Services\Home\HomeRiskCatalogue;
use App\Services\Motor\MotorListOptions;
use App\Services\Motor\MotorRiskCatalogue;
use App\Services\Motor\PrivateCarProvider;
use Illuminate\Support\Facades\Context;

/**
 * Question sections for an agent-started quotation.
 * Taxi and Private Car reuse the questions already stored for those products.
 * Home shows only the field names stored on the product. Other products are not given invented questions.
 */
class InternalQuoteSections
{
    public function __construct(
        private MotorRiskCatalogue $catalogue,
        private HomeRiskCatalogue $homeCatalogue,
        private MotorListOptions $lists,
        private PrivateCarProvider $providers,
    ) {}

    /**
     * @return array<string, array{label: string, note: string, fields: list<array<string, mixed>>}>
     */
    public function forProduct(string $productCode, ?Brand $brand = null, ?string $listSection = null): array
    {
        return match ($productCode) {
            'taxi' => $this->taxi(),
            'private_car' => $this->privateCar($brand, $listSection),
            'home' => $this->home(),
            default => [],
        };
    }

    public function capture(string $productCode): string
    {
        return match ($productCode) {
            'taxi', 'private_car' => 'stored_questions',
            'home' => 'stored_questions',
            default => 'not_available',
        };
    }

    /**
     * @return array<string, array{label: string, note: string, fields: list<array<string, mixed>>}>
     */
    private function taxi(): array
    {
        $sections = [];

        foreach (config('quote.products.taxi.steps', []) as $key => $step) {
            if (! is_array($step) || in_array($key, ['summary', 'review', 'payment'], true)) {
                continue;
            }

            $fields = [];

            foreach ($step['fields'] ?? [] as $field) {
                if (! is_array($field)) {
                    continue;
                }

                if ($key === 'about' && in_array($field['name'] ?? null, ['title', 'first_name', 'last_name', 'phone'], true)) {
                    continue;
                }

                $field['complete_rules'] = $field['rules'] ?? ['nullable', 'string'];
                $field['rules'] = $this->draftRules($field['complete_rules']);
                $fields[] = $field;
            }

            if ($fields === []) {
                continue;
            }

            $sections[$key] = [
                'label' => (string) ($step['label'] ?? $key),
                'note' => 'These are the Taxi questions already used by Quote & Buy. Saving a draft does not send them to NVT.',
                'fields' => $fields,
            ];
        }

        return $sections;
    }

    /**
     * @return array<string, array{label: string, note: string, fields: list<array<string, mixed>>}>
     */
    private function privateCar(?Brand $brand = null, ?string $listSection = null): array
    {
        if (! $brand instanceof Brand) {
            $brandId = Context::get('brand_id');
            $brand = is_string($brandId) ? Brand::query()->find($brandId) : null;
        }
        $nvtQuestions = $this->providers->questions($brand) === 'nvt';
        $groups = [
            'vehicle' => ['label' => 'Vehicle', 'names' => ['registration', 'vehicle_entry', 'vehicle_details_source', 'vehicle_lookup_snapshot', 'make', 'model', 'year', 'engine_size', 'seats', 'fuel', 'vehicle_value', 'commuting', 'personal_business', 'employer_business', 'another_business', 'carriage_of_goods', 'extended_use', 'permitted_drivers', 'owner', 'keeper', 'daytime_parking', 'ionad_day_location', 'overnight_parking', 'ionad_night_location', 'has_security', 'alarm_fitted', 'alarm_make', 'immobiliser_fitted', 'immobiliser_make', 'tracker_fitted', 'tracker_make', 'transmission', 'annual_mileage', 'private_mileage', 'business_mileage', 'vehicle_modified', 'modification_details']],
            'address' => ['label' => 'Address', 'names' => ['postcode', 'address_line_1', 'address_line_2', 'city', 'vehicle_kept_at_address', 'overnight_postcode']],
            'driver' => ['label' => 'Drivers', 'names' => ['title', 'gender', 'date_of_birth', 'employment_status', 'occupation', 'employer_business_type', 'occupation_full_time', 'sporting_profession', 'sporting_profession_other', 'team_club', 'industry', 'marital_status', 'licence_type', 'licence_date', 'licence_held', 'licence_unit', 'licence_country', 'uk_resident_since_birth', 'uk_resident_since', 'licence_number', 'ncb_years', 'ncb_protected', 'ncb_country', 'ncb_type', 'convictions', 'conviction_details', 'conviction_date', 'claims', 'claim_details', 'claim_date', 'claim_value', 'medical_condition', 'medical_details']],
            'cover' => ['label' => 'Cover', 'names' => ['cover_type', 'voluntary_excess', 'household_vehicles', 'uses_other_vehicles', 'other_vehicle_type', 'previous_insurer', 'ever_insured', 'inception_date', 'insurance_refused', 'insurance_cancelled', 'insurer_declined_or_special_terms', 'disclosures']],
        ];

        if ($nvtQuestions) {
            array_splice($groups['vehicle']['names'], 11, 0, ['usage', 'driver_usage_frequency']);
            $groups['address']['names'][] = 'house_number';
            $afterOccupation = array_search('occupation', $groups['driver']['names'], true);
            array_splice($groups['driver']['names'], is_int($afterOccupation) ? $afterOccupation + 1 : count($groups['driver']['names']), 0, ['employers_business', 'homeowner', 'smoker', 'children_under_16']);
            $groups['driver']['names'] = array_values(array_filter(
                $groups['driver']['names'],
                fn (string $name): bool => $name !== 'industry',
            ));
            $groups['driver']['names'][] = 'non_rta_convictions';
        } else {
            $groups['driver']['names'] = array_values(array_filter(
                $groups['driver']['names'],
                fn (string $name): bool => ! in_array($name, ['industry', 'licence_held', 'licence_unit'], true),
            ));
        }

        if (! $brand instanceof Brand || $brand->code !== 'HBR') {
            $groups['driver']['names'] = array_values(array_filter(
                $groups['driver']['names'],
                fn (string $name): bool => ! in_array($name, ['sporting_profession', 'sporting_profession_other', 'team_club'], true),
            ));
        }
        $fields = collect($this->catalogue->fields('private_car'))->keyBy('name');
        $required = ['registration', 'make', 'model', 'postcode', 'address_line_1', 'city', 'date_of_birth', 'licence_type', 'cover_type', 'inception_date'];
        $nvtRating = $this->providers->usesNvtRating($brand);
        $nvtVehicle = $this->providers->usesNvtVehicle($brand);
        $sections = [];

        foreach ($groups as $key => $group) {
            $hydrate = $listSection === null || $key === $listSection;

            if ($hydrate && $brand instanceof Brand) {
                $raw = [];

                foreach ($group['names'] as $name) {
                    $field = $fields->get($name);

                    if (is_array($field)) {
                        $raw[] = $field;
                    }
                }

                $this->lists->preload($brand, $raw);
            }

            $sections[$key] = [
                'label' => $group['label'],
                'note' => 'Save this section. No quotation request is sent.',
                'fields' => array_values(array_filter(array_map(
                    function (string $name) use ($fields, $brand, $required, $key, $listSection, $nvtRating, $nvtVehicle, $nvtQuestions): ?array {
                        $field = $fields->get($name);

                        if (! is_array($field) || (($field['nvt_only'] ?? false) === true && ! $nvtQuestions) || (($field['open_gi_only'] ?? false) === true && $nvtQuestions)) {
                            return null;
                        }

                        $hydrate = $listSection === null || $key === $listSection;

                        if ($hydrate && $brand instanceof Brand) {
                            $field = $this->lists->apply($brand, $field);
                        }

                        if (in_array($field['name'], ['licence_country', 'ncb_country'], true)) {
                            $field['country_choice'] = true;
                        }

                        if ($field['name'] === 'employers_business') {
                            $field['label'] = 'Employer\'s business';
                            $field['help'] = 'NVT calls this the employer business category. It is the industry classification sent as MainEmployment. Occupation stays a separate question.';
                        }

                        if ($field['name'] === 'industry') {
                            $field['help'] = $nvtRating
                                ? 'Industry is kept on the quotation. It is not sent, it does not change the occupation, and it does not stop a rating check. A customer-ready offer still needs the insurer disclosure confirmed.'
                                : 'The industry note stays on the quotation and is not sent. Employer\'s business is the separate Open GI business-type question.';
                        }

                        if ($field['name'] === 'model') {
                            $field['help'] = $nvtVehicle
                                ? 'The model is filled from the registration lookup when it is returned. It is kept on the quotation.'
                                : 'The model is kept on the quotation. Open GI has no Model element, and the model name is not sent as the vehicle code.';
                        }

                        if ($field['name'] === 'licence_date') {
                            $field['help'] = $nvtRating
                                ? 'The date the driver has held this licence.'
                                : 'Enter the date as DD/MM/YYYY. The years held are calculated from this date.';
                        }

                        if ($field['name'] === 'sporting_profession') {
                            $field['help'] = $nvtRating
                                ? 'A sporting profession is kept on the quotation. It does not replace the occupation and it does not stop a rating check. It is not sent until the insurer confirms a field for it.'
                                : 'Kept for All Sport. A named sporting profession is not sent to Open GI because the Motor schema has no element for it. It does not block a diagnostic UAT request and it does not replace the occupation.';
                        }

                        if ($field['name'] === 'team_club') {
                            $field['help'] = 'Enter the club, team or organisation. It is kept on the quotation and is not sent for rating.';
                        }

                        if ($hydrate && ($field['requires_provider_field'] ?? false) === true && ($field['field_list'] ?? false) !== true && ($field['verified_list'] ?? false) !== true && ($field['configuration_required'] ?? false) !== true) {
                            return null;
                        }

                        if (in_array($field['name'], $required, true)) {
                            $complete = array_values(array_filter(
                                $field['rules'],
                                fn (string $rule): bool => $rule !== 'nullable',
                            ));
                            array_unshift($complete, 'required');
                            $field['complete_rules'] = $complete;
                        }

                        return $field;
                    },
                    $group['names'],
                ))),
            ];
        }

        return $sections;
    }

    /**
     * @return array<string, array{label: string, note: string, fields: list<array<string, mixed>>}>
     */
    private function home(): array
    {
        $fields = collect($this->homeCatalogue->fields())->keyBy('name');
        $sections = [];

        foreach ($this->homeCatalogue->sections() as $key => $group) {
            $sections[$key] = [
                'label' => $group['label'],
                'note' => 'These Home questions are shared with the public journey. Open GI rating is not connected, so the answers are saved and no HostedQuotes request is sent.',
                'fields' => array_values(array_filter(array_map(
                    fn (string $name): ?array => $fields->get($name),
                    $group['names'],
                ))),
            ];
        }

        return $sections;
    }

    /**
     * @param  list<string>  $rules
     * @return list<string>
     */
    private function draftRules(array $rules): array
    {
        $kept = array_values(array_filter(
            $rules,
            fn (string $rule): bool => $rule !== 'required' && ! str_starts_with($rule, 'required_'),
        ));

        array_unshift($kept, 'nullable');

        return $kept;
    }
}
