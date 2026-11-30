<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreLossPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('products.configure') === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'permitted' => ['nullable', 'boolean'],
            'manager_limit' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'director_limit' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'director_required_above' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'monthly_budget' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'prohibited_products' => ['nullable', 'string', 'max:500'],
            'prohibited_schemes' => ['nullable', 'string', 'max:500'],
            'reason_required' => ['nullable', 'boolean'],
            'finance_approval_required' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->boolean('permitted')) {
                return;
            }

            if ($this->input('manager_limit') === null || $this->input('manager_limit') === '') {
                $validator->errors()->add('manager_limit', 'Enter the most a manager may authorise this brand to lose.');
            }

            if ($this->input('director_limit') === null || $this->input('director_limit') === '') {
                $validator->errors()->add('director_limit', 'Enter the most a director may authorise this brand to lose.');
            }
        });
    }
}
