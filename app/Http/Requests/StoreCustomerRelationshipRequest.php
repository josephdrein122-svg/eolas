<?php

namespace App\Http\Requests;

use App\Enums\CustomerType;
use App\Models\Customer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCustomerRelationshipRequest extends FormRequest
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
        $customer = $this->route('customer');
        $organisation = $customer instanceof Customer && $customer->type === CustomerType::Organisation;

        return [
            'individual_id' => [$organisation ? 'required' : 'prohibited', 'ulid'],
            'organisation_id' => [$organisation ? 'prohibited' : 'required', 'ulid'],
            'relationship_type' => ['required', Rule::in(['director', 'employee', 'contact', 'driver', 'proprietor', 'other'])],
            'job_title' => ['nullable', 'string', 'max:100'],
            'is_primary_contact' => ['sometimes', 'boolean'],
        ];
    }
}
