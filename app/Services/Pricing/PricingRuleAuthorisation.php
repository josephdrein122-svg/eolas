<?php

namespace App\Services\Pricing;

class PricingRuleAuthorisation
{
    /**
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public static function errors(array $input): array
    {
        $errors = [];
        $type = (string) ($input['rule_type'] ?? '');
        $action = (string) ($input['action'] ?? '');
        $field = (string) ($input['condition_field'] ?? '');
        $operator = (string) ($input['condition_operator'] ?? '');
        $status = (string) ($input['status'] ?? 'draft');

        $shape = match ($type) {
            'postcode_discount' => $field === 'postcode_district' && $operator === 'eq' && $action === 'discount',
            'age_band' => $field === 'driver_age' && in_array($operator, ['between', 'gte', 'lte'], true) && in_array($action, ['discount', 'increase'], true),
            'licensing_referral' => $field === 'licensing_authority' && $operator === 'eq' && $action === 'refer',
            'scheme_exclusion' => $field === 'vehicle_age' && in_array($operator, ['gt', 'gte'], true) && $action === 'exclude',
            'premium_band' => $field === 'annual_premium' && $operator === 'between' && in_array($action, ['discount', 'increase'], true),
            'adjustment' => PricingAdjustmentDesk::allows($field, $operator) && in_array($action, ['discount', 'increase'], true),
            default => false,
        };

        if (! $shape) {
            $errors[] = 'The condition and action do not match this rule type.';
        }

        if ($operator === 'between' && blank($input['condition_value_to'] ?? null)) {
            $errors[] = 'Enter both ends of the band.';
        }

        foreach (self::extras($input) as $extra) {
            if (! PricingAdjustmentDesk::allows($extra['field'], $extra['operator'])) {
                $errors[] = 'One of the extra conditions is not a supported combination.';

                continue;
            }

            if ($extra['operator'] === 'between' && blank($extra['value_to'])) {
                $errors[] = 'Enter both ends of each extra band.';
            }

            $errors = array_merge($errors, self::valueErrors($extra['field'], $extra['value']));
        }

        if ($type === 'adjustment') {
            $errors = array_merge($errors, self::valueErrors($field, (string) ($input['condition_value'] ?? '')));
        }

        if ($action === 'exclude' && blank($input['provider_scheme_id'] ?? null)) {
            $errors[] = 'A scheme exclusion has to name the scheme it hides.';
        }

        if ($status !== 'active') {
            return $errors;
        }

        if (in_array($action, ['discount', 'increase'], true)) {
            $funding = $action === 'discount' ? 'commission' : 'broker_fee';
            $fundingOk = in_array($type, ['premium_band', 'adjustment'], true) && $action === 'discount'
                ? in_array($input['funding_source'] ?? null, ['commission', 'broker_fee'], true)
                : ($input['funding_source'] ?? null) === $funding;

            if (! $fundingOk) {
                $errors[] = $type === 'adjustment' && $action === 'discount'
                    ? 'Choose commission or a broker charge as the funding before this can be active.'
                    : ($action === 'discount'
                        ? 'An authorised discount has to be funded from commission.'
                        : 'An authorised broker charge has to be funded as a broker charge.');
            }

            if (blank($input['adjustment_value'] ?? null) || (float) $input['adjustment_value'] <= 0) {
                $errors[] = 'Enter the adjustment amount before activating this rule.';
            }

            if (blank($input['permitted_limit'] ?? null)) {
                $errors[] = 'Enter a permitted limit before activating this rule.';
            } elseif (($input['calculation_basis'] ?? null) === 'amount' && (float) $input['permitted_limit'] < (float) ($input['adjustment_value'] ?? 0)) {
                $errors[] = 'The permitted limit is below the adjustment.';
            }
        }

        if (in_array($action, ['refer', 'exclude'], true) && strlen(trim((string) ($input['rationale'] ?? ''))) < 10) {
            $errors[] = 'An underwriting rule needs a documented rationale before it can be approved.';
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array{field: string, operator: string, value: string, value_to: ?string}>
     */
    public static function extras(array $input): array
    {
        $rows = is_array($input['extra_conditions'] ?? null) ? $input['extra_conditions'] : [];
        $extras = [];

        foreach ($rows as $row) {
            if (! is_array($row) || blank($row['field'] ?? null) || blank($row['value'] ?? null)) {
                continue;
            }

            $extras[] = [
                'field' => (string) $row['field'],
                'operator' => (string) ($row['operator'] ?? ''),
                'value' => (string) $row['value'],
                'value_to' => filled($row['value_to'] ?? null) ? (string) $row['value_to'] : null,
            ];
        }

        return $extras;
    }

    /**
     * @return list<string>
     */
    private static function valueErrors(string $field, string $value): array
    {
        $definition = PricingAdjustmentDesk::fields()[$field] ?? null;
        $kind = $definition['kind'] ?? null;
        $label = $definition['label'] ?? $field;

        if ($kind === 'number' && ! is_numeric($value)) {
            return ['Enter a number for '.$label.'.'];
        }

        if ($kind === 'yesno' && ! in_array(mb_strtolower($value), ['yes', 'no'], true)) {
            return ['Claims and convictions use yes or no.'];
        }

        if ($kind === 'place' && PricingPlaces::canonical($value) === null) {
            return ['Choose a place from the list.'];
        }

        return [];
    }
}
