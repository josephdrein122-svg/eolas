<?php

namespace App\Http\Requests;

use App\Enums\PolicyStatus;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Scheme;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreInsurancePolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', InsurancePolicy::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'quotation_id' => ['nullable', 'ulid'],
            'customer_id' => ['required_without:quotation_id', 'nullable', 'ulid'],
            'product_id' => ['required_without:quotation_id', 'nullable', 'ulid'],
            'insurer_id' => ['required', 'ulid'],
            'scheme_id' => ['nullable', 'ulid'],
            'status' => ['nullable', Rule::enum(PolicyStatus::class)],
            'inception_date' => ['nullable', 'date', 'required_without:quotation_id'],
            'expiry_date' => ['nullable', 'date'],
            'gross_premium' => ['nullable', 'numeric', 'min:0'],
            'ipt' => ['nullable', 'numeric', 'min:0'],
            'fees' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'inception_date.required_without' => 'Please enter the policy inception date.',
            'inception_date.date' => 'Please enter the policy inception date.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->filled('inception_date') && $this->filled('expiry_date') && strtotime((string) $this->input('expiry_date')) <= strtotime((string) $this->input('inception_date'))) {
                $validator->errors()->add('expiry_date', 'The expiry date must be after the inception date.');
            }

            $brandId = Context::get('brand_id');
            if (! $this->filled('quotation_id') && $this->filled('product_id') && is_string($brandId)) {
                $available = Product::query()
                    ->whereKey($this->input('product_id'))
                    ->whereHas('brands', fn ($query) => $query->where('brands.id', $brandId))
                    ->exists();
                if (! $available) {
                    $validator->errors()->add('product_id', 'Choose a product for this brand.');
                }
            }

            if ($this->filled('customer_id') && ! Customer::query()->whereKey($this->input('customer_id'))->exists()) {
                $validator->errors()->add('customer_id', 'Choose a customer for this brand.');
            }

            if ($this->filled('quotation_id')) {
                $quotation = Quotation::query()->find($this->input('quotation_id'));
                if (! $quotation instanceof Quotation) {
                    $validator->errors()->add('quotation_id', 'Choose a quotation for this brand.');
                } elseif ($this->filled('customer_id') && $quotation->customer_id !== $this->input('customer_id')) {
                    $validator->errors()->add('customer_id', 'The customer does not match the quotation.');
                }
            }

            if ($this->filled('scheme_id') && $this->filled('insurer_id')) {
                $matches = Scheme::query()
                    ->whereKey($this->input('scheme_id'))
                    ->where('insurer_id', $this->input('insurer_id'))
                    ->exists();
                if (! $matches) {
                    $validator->errors()->add('scheme_id', 'Choose a scheme for the selected insurer.');
                }
            }
        });
    }
}
