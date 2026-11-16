<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCustomerNoteRequest extends FormRequest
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
            'body' => ['required', 'string', 'max:5000'],
            'pinned' => ['sometimes', 'boolean'],
            'follow_up' => ['sometimes', 'boolean'],
            'follow_up_title' => ['nullable', 'string', 'max:160'],
            'follow_up_due' => ['nullable', 'date'],
        ];
    }
}
