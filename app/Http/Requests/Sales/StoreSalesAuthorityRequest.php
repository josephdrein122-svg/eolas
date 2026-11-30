<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;

class StoreSalesAuthorityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('products.configure') === true;
    }

    protected function prepareForValidation(): void
    {
        $codes = $this->input('product_codes');

        if (is_string($codes)) {
            $this->merge([
                'product_codes' => array_values(array_filter(array_map('trim', explode(',', $codes)))),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'scope' => ['required', 'in:brand,team,role,user'],
            'team_id' => ['nullable', 'required_if:scope,team', 'string'],
            'role_id' => ['nullable', 'required_if:scope,role', 'string'],
            'user_id' => ['nullable', 'required_if:scope,user', 'string'],
            'product_codes' => ['nullable', 'array'],
            'product_codes.*' => ['string', 'max:40'],
            'manual_quotes' => ['nullable', 'boolean'],
            'amend_broker_fees' => ['nullable', 'boolean'],
            'max_fixed_discount' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'max_percent_discount' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'max_fee_waiver' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'max_price_increase' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'request_overrides' => ['nullable', 'boolean'],
            'approve_referrals' => ['nullable', 'boolean'],
            'activate_pricing_rules' => ['nullable', 'boolean'],
            'view_commission' => ['nullable', 'boolean'],
            'authorise_quotes' => ['nullable', 'boolean'],
        ];
    }
}
