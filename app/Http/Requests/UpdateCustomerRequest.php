<?php

namespace App\Http\Requests;

use App\Enums\CustomerStatus;
use App\Enums\CustomerType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('customer')) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(CustomerType::class)],
            'status' => ['required', Rule::enum(CustomerStatus::class)],
            'title' => ['nullable', 'string', 'max:20'],
            'first_name' => ['nullable', 'string', 'max:100', Rule::requiredIf($this->input('type') === CustomerType::Individual->value)],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100', Rule::requiredIf($this->input('type') === CustomerType::Individual->value)],
            'organisation_name' => ['nullable', 'string', 'max:200', Rule::requiredIf($this->input('type') === CustomerType::Organisation->value)],
            'trading_name' => ['nullable', 'string', 'max:200'],
            'company_number' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'mobile' => ['nullable', 'string', 'max:30'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'preferred_contact' => ['nullable', Rule::in(['email', 'phone', 'mobile', 'post'])],
        ];
    }
}
