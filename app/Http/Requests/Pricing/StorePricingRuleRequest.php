<?php

namespace App\Http\Requests\Pricing;

use App\Models\ProviderScheme;
use App\Services\Pricing\PricingAdjustmentDesk;
use App\Services\Pricing\PricingRuleAuthorisation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePricingRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('products.configure') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'rule_type' => ['required', Rule::in(['postcode_discount', 'age_band', 'licensing_referral', 'scheme_exclusion', 'premium_band', 'adjustment'])],
            'product_code' => ['nullable', 'string', 'max:40'],
            'provider_scheme_id' => ['nullable', 'string'],
            'status' => ['required', Rule::in(['draft', 'active', 'paused'])],
            'priority' => ['required', 'integer', 'min:1', 'max:999'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'condition_field' => ['required', Rule::in(array_keys(PricingAdjustmentDesk::fields()))],
            'condition_operator' => ['required', Rule::in(array_keys(PricingAdjustmentDesk::operators()))],
            'condition_value' => ['required', 'string', 'max:120'],
            'condition_value_to' => ['nullable', 'string', 'max:120'],
            'extra_conditions' => ['nullable', 'array', 'max:4'],
            'extra_conditions.*.field' => ['nullable', 'string', Rule::in(array_keys(PricingAdjustmentDesk::fields()))],
            'extra_conditions.*.operator' => ['nullable', 'string', Rule::in(array_keys(PricingAdjustmentDesk::operators()))],
            'extra_conditions.*.value' => ['nullable', 'string', 'max:120'],
            'extra_conditions.*.value_to' => ['nullable', 'string', 'max:120'],
            'action' => ['required', Rule::in(['discount', 'increase', 'refer', 'exclude'])],
            'calculation_basis' => ['nullable', Rule::in(['amount', 'percent'])],
            'adjustment_value' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999.99'],
            'funding_source' => ['nullable', Rule::in(['commission', 'broker_fee'])],
            'permitted_limit' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999.99'],
            'rationale' => ['nullable', 'string', 'max:2000'],
            'audience' => ['required', Rule::in(['both', 'agent', 'customer'])],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $schemeId = $this->input('provider_scheme_id');

            if (filled($schemeId)) {
                $scheme = ProviderScheme::query()->find($schemeId);

                if (! $scheme instanceof ProviderScheme || $scheme->brand_id !== $this->user()?->currentBrand?->id) {
                    $validator->errors()->add('provider_scheme_id', 'Choose a scheme from this brand.');
                }
            }

            foreach (PricingRuleAuthorisation::errors($this->all()) as $message) {
                $validator->errors()->add('rule', $message);
            }
        });
    }
}
