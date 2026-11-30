<?php

namespace App\Services\Pricing;

use App\Models\PricingRule;

/**
 * Separate desks for discounts and increases. Each desk shows one family of conditions.
 */
class PricingAdjustmentDesk
{
    /**
     * @return array<string, array{label: string, intro: string, fields: list<string>}>
     */
    public static function desks(): array
    {
        return [
            'premium' => [
                'label' => 'Premium',
                'intro' => 'Discount or increase from the insurer premium. A band can stand on its own, or it can also require a postcode, place, age, or history answer.',
                'fields' => ['annual_premium'],
            ],
            'location' => [
                'label' => 'Location',
                'intro' => 'Use a postcode prefix such as N1, a district such as TQ4, or a place such as Devon. PL is used for both Devon and Cornwall.',
                'fields' => ['postcode', 'postcode_district', 'location'],
            ],
            'driver' => [
                'label' => 'Driver',
                'intro' => 'Age, years since the driving test, and occupation. These use the answers already saved on the quotation.',
                'fields' => ['driver_age', 'licence_years', 'occupation'],
            ],
            'history' => [
                'label' => 'History',
                'intro' => 'Claims, convictions, no-claims years, and the taxi licensing authority. A blank answer does not count as No.',
                'fields' => ['claims', 'convictions', 'ncb_years', 'licensing_authority'],
            ],
            'vehicle' => [
                'label' => 'Vehicle',
                'intro' => 'Vehicle age and value from the saved risk. A missing value does not match a band.',
                'fields' => ['vehicle_age', 'vehicle_value'],
            ],
        ];
    }

    /**
     * @return array<string, array{label: string, kind: string, operators: list<string>}>
     */
    public static function fields(): array
    {
        $number = ['between', 'gte', 'lte', 'gt', 'lt', 'eq'];

        return [
            'annual_premium' => ['label' => 'Insurer premium', 'kind' => 'number', 'operators' => $number],
            'postcode' => ['label' => 'Postcode', 'kind' => 'text', 'operators' => ['starts_with', 'eq']],
            'postcode_district' => ['label' => 'Postcode district', 'kind' => 'text', 'operators' => ['eq', 'starts_with']],
            'location' => ['label' => 'Place', 'kind' => 'place', 'operators' => ['eq']],
            'driver_age' => ['label' => 'Driver age', 'kind' => 'number', 'operators' => $number],
            'licence_years' => ['label' => 'Years since the driving test', 'kind' => 'number', 'operators' => $number],
            'occupation' => ['label' => 'Occupation', 'kind' => 'text', 'operators' => ['eq']],
            'claims' => ['label' => 'Claims in the last 5 years', 'kind' => 'yesno', 'operators' => ['eq']],
            'convictions' => ['label' => 'Convictions in the last 5 years', 'kind' => 'yesno', 'operators' => ['eq']],
            'ncb_years' => ['label' => 'No-claims years', 'kind' => 'number', 'operators' => $number],
            'vehicle_age' => ['label' => 'Vehicle age', 'kind' => 'number', 'operators' => $number],
            'vehicle_value' => ['label' => 'Vehicle value', 'kind' => 'number', 'operators' => $number],
            'licensing_authority' => ['label' => 'Licensing authority', 'kind' => 'text', 'operators' => ['eq']],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function operators(): array
    {
        return [
            'eq' => 'Equals',
            'between' => 'Between',
            'gt' => 'Greater than',
            'gte' => 'At least',
            'lt' => 'Less than',
            'lte' => 'At most',
            'starts_with' => 'Starts with',
        ];
    }

    /**
     * @return array{label: string, intro: string, fields: list<string>}|null
     */
    public static function find(string $key): ?array
    {
        return self::desks()[$key] ?? null;
    }

    public static function allows(string $field, string $operator): bool
    {
        $definition = self::fields()[$field] ?? null;

        return $definition !== null && in_array($operator, $definition['operators'], true);
    }

    public static function describe(PricingRule $rule): string
    {
        $parts = [self::clause($rule->condition_field, $rule->condition_operator, $rule->condition_value, $rule->condition_value_to)];

        foreach ($rule->extra_conditions ?? [] as $extra) {
            if (! is_array($extra)) {
                continue;
            }

            $parts[] = self::clause(
                (string) ($extra['field'] ?? ''),
                (string) ($extra['operator'] ?? ''),
                (string) ($extra['value'] ?? ''),
                isset($extra['value_to']) ? (string) $extra['value_to'] : null,
            );
        }

        $change = match ($rule->action) {
            'discount' => 'Discount',
            'increase' => 'Increase',
            'refer' => 'Refer',
            'exclude' => 'Exclude',
            default => ucfirst((string) $rule->action),
        };

        if (in_array($rule->action, ['discount', 'increase'], true) && $rule->adjustment_value !== null) {
            $change .= $rule->calculation_basis === 'percent'
                ? ' '.rtrim(rtrim((string) $rule->adjustment_value, '0'), '.').'%'
                : ' £'.number_format((float) $rule->adjustment_value, 2);
        }

        return 'When '.implode(' and ', $parts).'. '.$change.'.';
    }

    public static function onDesk(PricingRule $rule, string $desk): bool
    {
        $fields = self::desks()[$desk]['fields'] ?? [];

        if (in_array($rule->condition_field, $fields, true)) {
            return true;
        }

        foreach ($rule->extra_conditions ?? [] as $extra) {
            if (is_array($extra) && in_array((string) ($extra['field'] ?? ''), $fields, true)) {
                return true;
            }
        }

        return match ($desk) {
            'premium' => $rule->rule_type === 'premium_band',
            'location' => $rule->rule_type === 'postcode_discount',
            'driver' => $rule->rule_type === 'age_band',
            'history' => $rule->rule_type === 'licensing_referral',
            'vehicle' => $rule->rule_type === 'scheme_exclusion',
            default => false,
        };
    }

    private static function clause(string $field, string $operator, string $value, ?string $valueTo): string
    {
        $label = self::fields()[$field]['label'] ?? $field;
        $word = self::operators()[$operator] ?? $operator;
        $shown = $operator === 'between' && filled($valueTo)
            ? $value.' and '.$valueTo
            : $value;

        return mb_strtolower($label).' '.mb_strtolower($word).' '.$shown;
    }
}
