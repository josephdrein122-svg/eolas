<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class OpenGiProspectTestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('integrations.manage') === true;
    }

    protected function prepareForValidation(): void
    {
        $blank = [];

        foreach (['address_line_2', 'county', 'private_mileage', 'business_mileage', 'ncb_years', 'ncb_type', 'insurer'] as $field) {
            if ($this->input($field) === '') {
                $blank[$field] = null;
            }
        }

        $this->merge($blank);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [
            'submission_token' => ['required', 'uuid'],
            'title' => ['required', 'string', 'max:20'],
            'first_name' => ['required', 'string', 'max:40'],
            'surname' => ['required', 'string', 'max:40'],
            'date_of_birth' => ['required', 'date_format:d/m/Y'],
            'email' => ['required', 'email', 'max:80'],
            'telephone' => ['required', 'string', 'max:20'],
            'address_line_1' => ['required', 'string', 'max:80'],
            'address_line_2' => ['nullable', 'string', 'max:80'],
            'town' => ['required', 'string', 'max:40'],
            'county' => ['nullable', 'string', 'max:40'],
            'postcode' => ['required', 'string', 'max:10'],
            'registration' => ['required', 'string', 'max:12'],
            'cover_date' => ['required', 'date_format:d/m/Y'],
            'private_mileage' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'business_mileage' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'ncb_years' => ['nullable', 'integer', 'min:0', 'max:50'],
            'ncb_type' => ['nullable', 'string', 'max:10'],
            'owner' => ['required', 'string', 'max:10'],
            'keeper' => ['required', 'string', 'max:10'],
            'insurer' => ['nullable', 'string', 'max:80'],
        ];

        if ($this->routeIs('open-gi-test.store')) {
            $rules['confirmed'] = ['required', 'accepted'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function prospect(): array
    {
        $fields = [
            'title', 'first_name', 'surname', 'date_of_birth', 'email', 'telephone',
            'address_line_1', 'address_line_2', 'town', 'county', 'postcode',
            'registration', 'cover_date', 'private_mileage', 'business_mileage',
            'ncb_years', 'ncb_type', 'owner', 'keeper', 'insurer',
        ];
        $prospect = [];

        foreach ($fields as $field) {
            $prospect[$field] = trim((string) ($this->validated($field) ?? ''));
        }

        return $prospect;
    }
}
