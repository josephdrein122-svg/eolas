<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AskEolasRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('ai.use') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:2000'],
            'customer_id' => ['nullable', 'ulid'],
            'assistant' => ['nullable', 'string', 'max:40'],
        ];
    }
}
