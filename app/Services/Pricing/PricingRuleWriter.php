<?php

namespace App\Services\Pricing;

use App\Models\Brand;
use App\Models\PricingRule;
use App\Models\PricingRuleAudit;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class PricingRuleWriter
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function save(?PricingRule $rule, array $input, User $user, Brand $brand): PricingRule
    {
        $this->guard($input);
        $before = $rule?->attributesToArray();
        $creating = ! $rule instanceof PricingRule;
        $rule ??= new PricingRule([
            'brand_id' => $brand->id,
            'created_by' => $user->id,
        ]);

        if ($rule->brand_id !== $brand->id) {
            abort(404);
        }

        $rule->fill($this->attributes($input, $user));

        if (array_key_exists('extra_conditions', $input)) {
            $rule->extra_conditions = PricingRuleAuthorisation::extras($input);
        }

        $rule->updated_by = $user->id;
        $rule->save();
        $this->audit($rule, $user, $creating ? 'created' : 'updated', $before, $creating ? 'created' : 'updated');

        return $rule;
    }

    public function duplicate(PricingRule $rule, User $user): PricingRule
    {
        $copy = $rule->replicate(['approved_by', 'approved_at']);
        $copy->name = 'Copy of '.$rule->name;
        $copy->status = 'draft';
        $copy->approved_by = null;
        $copy->approved_at = null;
        $copy->created_by = $user->id;
        $copy->updated_by = $user->id;
        $copy->save();
        $this->audit($copy, $user, 'duplicated', null, 'duplicated from '.$rule->name);

        return $copy;
    }

    public function changeStatus(PricingRule $rule, string $status, User $user): PricingRule
    {
        $input = $rule->attributesToArray();
        $input['status'] = $status;
        $this->guard($input);
        $before = $rule->attributesToArray();
        $rule->status = $status;
        $rule->approved_by = $status === 'active' ? $user->id : null;
        $rule->approved_at = $status === 'active' ? now() : null;
        $rule->updated_by = $user->id;
        $rule->save();
        $verb = match ($status) {
            'active' => 'activated',
            'paused' => 'paused',
            default => 'returned to draft',
        };
        $this->audit($rule, $user, $verb, $before, $verb);

        return $rule;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function guard(array $input): void
    {
        $errors = PricingRuleAuthorisation::errors($input);

        if ($errors !== []) {
            throw ValidationException::withMessages(['rule' => $errors]);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function attributes(array $input, User $user): array
    {
        $status = (string) $input['status'];

        return [
            'provider_scheme_id' => ($input['provider_scheme_id'] ?? null) ?: null,
            'product_code' => ($input['product_code'] ?? null) ?: null,
            'name' => $input['name'],
            'rule_type' => $input['rule_type'],
            'status' => $status,
            'priority' => (int) $input['priority'],
            'effective_from' => ($input['effective_from'] ?? null) ?: null,
            'effective_until' => ($input['effective_until'] ?? null) ?: null,
            'condition_field' => $input['condition_field'],
            'condition_operator' => $input['condition_operator'],
            'condition_value' => $input['condition_value'],
            'condition_value_to' => ($input['condition_value_to'] ?? null) ?: null,
            'action' => $input['action'],
            'calculation_basis' => ($input['calculation_basis'] ?? null) ?: null,
            'adjustment_value' => ($input['adjustment_value'] ?? null) !== '' && ($input['adjustment_value'] ?? null) !== null ? $input['adjustment_value'] : null,
            'funding_source' => ($input['funding_source'] ?? null) ?: null,
            'permitted_limit' => ($input['permitted_limit'] ?? null) !== '' && ($input['permitted_limit'] ?? null) !== null ? $input['permitted_limit'] : null,
            'rationale' => ($input['rationale'] ?? null) ?: null,
            'audience' => $input['audience'],
            'approved_by' => $status === 'active' ? $user->id : null,
            'approved_at' => $status === 'active' ? now() : null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     */
    private function audit(PricingRule $rule, User $user, string $action, ?array $before, string $verb): void
    {
        PricingRuleAudit::query()->create([
            'brand_id' => $rule->brand_id,
            'pricing_rule_id' => $rule->id,
            'user_id' => $user->id,
            'action' => $action,
            'summary' => $user->name.' '.$verb.' '.$rule->name.'.',
            'before' => $before,
            'after' => $rule->attributesToArray(),
        ]);
    }
}
