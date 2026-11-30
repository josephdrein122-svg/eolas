<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;

class DecideBrokerReferralRequest extends FormRequest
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
            'decision' => ['required', 'in:approved,rejected,more_information,referred_to_insurer,awaiting_insurer'],
            'notes' => ['required', 'string', 'min:5', 'max:2000'],
        ];
    }
}
