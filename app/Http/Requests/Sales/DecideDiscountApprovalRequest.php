<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;

class DecideDiscountApprovalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('quotes.view') === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'in:approved,rejected,amend,escalate'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'confirm_loss' => ['nullable', 'boolean'],
            'confirm_remittance' => ['nullable', 'boolean'],
            'acknowledge_review' => ['nullable', 'boolean'],
        ];
    }
}
