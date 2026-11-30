<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;

class StoreBrokerReferralRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('quotes.create') === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'option' => ['required', 'string'],
            'kind' => ['required', 'in:licensing,age,documents,manual_confirmation,other'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'evidence' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
