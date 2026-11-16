<?php

namespace App\Http\Requests;

use App\Models\Quotation;
use Illuminate\Foundation\Http\FormRequest;

class StoreQuotationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Quotation::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'customer_id' => ['required', 'ulid'],
            'product_id' => ['required', 'ulid'],
            'inception_date' => ['required', 'date'],
            'expiry_date' => ['nullable', 'date', 'after:inception_date'],
            'insurer_id' => ['nullable', 'ulid'],
            'scheme_id' => ['nullable', 'ulid'],
            'gross_premium' => ['nullable', 'numeric', 'min:0'],
            'ipt' => ['nullable', 'numeric', 'min:0'],
            'fees' => ['nullable', 'numeric', 'min:0'],
            'risk_summary' => ['nullable', 'string', 'max:2000'],
            'vehicle_registration' => ['nullable', 'string', 'max:20'],
        ];
    }
}
