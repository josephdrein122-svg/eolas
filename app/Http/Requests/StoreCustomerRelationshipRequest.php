<?php

namespace App\Http\Requests;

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
        return [
            'individual_id' => ['required', 'ulid'],
            'relationship_type' => ['required', Rule::in(['director', 'employee', 'contact', 'proprietor', 'other'])],
            'job_title' => ['nullable', 'string', 'max:100'],
            'is_primary_contact' => ['sometimes', 'boolean'],
        ];
    }
}
