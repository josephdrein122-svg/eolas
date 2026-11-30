<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;

class StoreDiscountApprovalRequest extends FormRequest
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
            'adjustment' => ['required', 'in:discount,waiver,increase'],
            'basis' => ['required', 'in:amount,percent'],
            'value' => ['required', 'numeric', 'gt:0'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
