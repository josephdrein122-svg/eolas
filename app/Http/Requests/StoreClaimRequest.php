<?php

namespace App\Http\Requests;

use App\Models\Claim;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreClaimRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Claim::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'customer_id' => ['nullable', 'ulid'],
            'policy_id' => ['nullable', 'ulid'],
            'type' => ['required', Rule::in(['claim', 'complaint'])],
            'summary' => ['required', 'string', 'max:500'],
        ];
    }
}
