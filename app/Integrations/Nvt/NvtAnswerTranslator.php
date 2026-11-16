<?php

namespace App\Integrations\Nvt;

/**
 * Translates a customer label into a confirmed NVT code.
 * An empty list leaves the stored answer unchanged.
 */
class NvtAnswerTranslator
{
    /**
     * @return array<string, string>
     */
    public function fields(): array
    {
        return [
            'cover_required' => 'CoverType',
            'usage' => 'Usage',
            'ncb_earned_on' => 'NCBType',
            'keeper' => 'Keeper',
            'kept_overnight' => 'VehicleKeptNight',
            'licensing_authority' => 'TaxiLicenceAuth',
            'marital_status' => 'MaritalStatus',
            'occupation' => 'MainEmploymentCategory',
            'licence_type' => 'LicenceType',
            'qualification_details' => 'QualificationCode',
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $responses
     * @return array<string, array<string, string>>
     */
    public function listsFrom(array $responses): array
    {
        $lists = [];

        foreach ($this->fields() as $type) {
            $items = [];

            foreach ($responses[$type]['enumerations'] ?? [] as $item) {
                if (is_array($item) && isset($item['code'], $item['description']) && (string) $item['code'] !== '') {
                    $items[(string) $item['code']] = (string) $item['description'];
                }
            }

            $lists[$type] = $items;
        }

        return $lists;
    }

    /**
     * @param  array<string, mixed>  $answers
     * @param  array<string, array<string, string>>  $lists
     * @return array{answers: array<string, mixed>, unresolved: list<string>}
     */
    /**
     * Daytime location, owner and legal-type labels have no confirmed NVT code.
     * A three-digit legal type already stored as a code is left unchanged.
     *
     * @param  array<string, mixed>  $answers
     * @return array{answers: array<string, mixed>, messages: list<string>}
     */
    public function withoutUnverified(array $answers): array
    {
        $messages = [];

        foreach ([
            'kept_day' => 'Where the vehicle is kept during the day',
            'owner' => 'Registered owner',
            'legal_type' => 'Proposer legal type',
        ] as $field => $label) {
            $value = trim((string) ($answers[$field] ?? ''));

            if ($value === '' || ($field === 'legal_type' && preg_match('/^\d{3}$/', $value) === 1)) {
                continue;
            }

            unset($answers[$field]);
            $messages[] = $label.' has no confirmed NVT code and was not added to the request.';
        }

        return [
            'answers' => $answers,
            'messages' => $messages,
        ];
    }

    /**
     * @param  array<string, mixed>  $answers
     * @param  array<string, array<string, string>>  $lists
     * @return array{answers: array<string, mixed>, unresolved: list<string>}
     */
    public function translate(array $answers, array $lists): array
    {
        $unresolved = [];

        foreach ($this->fields() as $field => $type) {
            if (! is_scalar($answers[$field] ?? null)) {
                continue;
            }

            $value = trim((string) $answers[$field]);

            if ($value === '' || ($lists[$type] ?? []) === []) {
                continue;
            }

            $code = $this->code($value, $lists[$type]);

            if ($code === null) {
                $unresolved[] = $field;

                continue;
            }

            $answers[$field] = $code;
        }

        return [
            'answers' => $answers,
            'unresolved' => $unresolved,
        ];
    }

    /**
     * @param  array<string, string>  $list
     */
    private function code(string $value, array $list): ?string
    {
        foreach ($list as $code => $description) {
            if (strcasecmp($value, (string) $code) === 0 || strcasecmp($value, $description) === 0) {
                return (string) $code;
            }
        }

        return null;
    }
}
