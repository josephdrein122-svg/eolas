<?php

namespace App\Http\Requests\Pricing;

use Brick\Math\BigDecimal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateBrokerSchemeRequest extends FormRequest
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
            'active' => ['required', 'boolean'],
            'new_business' => ['required', 'boolean'],
            'renewals' => ['required', 'boolean'],
            'agent_available' => ['required', 'boolean'],
            'customer_available' => ['required', 'boolean'],
            'referral_only' => ['required', 'boolean'],
            'discovery_status' => ['required', Rule::in(['discovered', 'verified', 'inactive'])],
            'adjustment_direction' => ['required', Rule::in(['none', 'discount', 'increase'])],
            'adjustment_basis' => ['required', Rule::in(['amount', 'percent'])],
            'adjustment_value' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999.99'],
            'adjustment_status' => ['required', Rule::in(['draft', 'active', 'paused'])],
            'funding_source' => ['nullable', Rule::in(['commission', 'broker_fee'])],
            'permitted_limit' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999.99'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->input('adjustment_direction') === 'none') {
                    return;
                }

                if ($this->input('adjustment_value') === null || $this->input('adjustment_value') === '') {
                    $validator->errors()->add('adjustment_value', 'Enter the discount or increase.');
                }

                if ($this->input('adjustment_basis') === 'percent' && (float) $this->input('adjustment_value') > 100) {
                    $validator->errors()->add('adjustment_value', 'A percentage cannot be more than 100.');
                }

                if ($this->input('adjustment_status') !== 'active') {
                    return;
                }

                $funding = $this->input('adjustment_direction') === 'discount' ? 'commission' : 'broker_fee';

                if ($this->input('funding_source') !== $funding) {
                    $validator->errors()->add('funding_source', $this->input('adjustment_direction') === 'discount'
                        ? 'A live discount needs commission funding.'
                        : 'A live increase needs an authorised broker charge.');
                }

                if ($this->input('permitted_limit') === null || $this->input('permitted_limit') === '') {
                    $validator->errors()->add('permitted_limit', 'Enter the permitted adjustment limit before this can go live.');
                }

                if ($this->input('adjustment_basis') === 'amount' && $this->filled('permitted_limit') && $this->filled('adjustment_value')) {
                    $value = BigDecimal::of((string) $this->input('adjustment_value'));
                    $limit = BigDecimal::of((string) $this->input('permitted_limit'));

                    if ($value->compareTo($limit) === 1) {
                        $validator->errors()->add('permitted_limit', 'The permitted limit is below this adjustment.');
                    }
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $flags = ['active', 'new_business', 'renewals', 'agent_available', 'customer_available', 'referral_only'];
        $prepared = [];

        foreach ($flags as $flag) {
            $prepared[$flag] = $this->boolean($flag);
        }

        if (! $this->filled('adjustment_status')) {
            $prepared['adjustment_status'] = 'draft';
        }

        if ($this->input('funding_source') === '') {
            $prepared['funding_source'] = null;
        }

        $this->merge($prepared);
    }
}
