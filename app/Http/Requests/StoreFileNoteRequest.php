<?php

namespace App\Http\Requests;

use App\Models\InsurancePolicy;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class StoreFileNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User || ! $this->canWrite($user)) {
            return false;
        }

        $quotation = $this->route('quotation');

        if ($quotation instanceof Quotation) {
            return $user->can('view', $quotation);
        }

        $policy = $this->route('insurancePolicy');

        return $policy instanceof InsurancePolicy && $user->can('view', $policy);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:5000'],
            'follow_up' => ['sometimes', 'boolean'],
            'follow_up_title' => ['nullable', 'string', 'max:160'],
            'follow_up_due' => ['nullable', 'date'],
        ];
    }

    private function canWrite(User $user): bool
    {
        return $user->hasPermission('quotes.create')
            || $user->hasPermission('customers.update')
            || $user->hasPermission('renewals.manage')
            || $user->hasPermission('tasks.manage');
    }
}
