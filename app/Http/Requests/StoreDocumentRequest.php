<?php

namespace App\Http\Requests;

use App\Models\Document;
use Illuminate\Foundation\Http\FormRequest;

class StoreDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Document::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx,xls,xlsx', 'max:20480'],
            'name' => ['nullable', 'string', 'max:180'],
            'customer_id' => ['nullable', 'ulid'],
            'quotation_id' => ['nullable', 'ulid'],
            'kind' => ['nullable', 'string', 'max:80'],
            'reference' => ['nullable', 'string', 'max:180'],
            'shared_on_portal' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Choose a file to store.',
            'file.mimes' => 'Store a PDF, Word document, spreadsheet, or image.',
            'file.max' => 'The file must be 20MB or smaller.',
        ];
    }
}
