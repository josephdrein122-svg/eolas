<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Support\AccessCatalogue;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->route('user');

        return $user instanceof User && ($this->user()?->can('update', $user) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $user = $this->route('user');

        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user instanceof User ? $user->id : null)],
            'job_title' => ['nullable', 'string', 'max:120'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'role_id' => ['required', 'ulid', Rule::exists('roles', 'id')->where(function ($query) use ($user): void {
                $currentId = $user instanceof User ? $user->roles()->value('id') : null;

                $query->where(function ($query) use ($currentId): void {
                    $query->whereIn('slug', AccessCatalogue::assignableRoleSlugs());

                    if (is_string($currentId) && $currentId !== '') {
                        $query->orWhere('id', $currentId);
                    }
                });
            })],
            'brand_ids' => ['required', 'array', 'min:1'],
            'brand_ids.*' => ['ulid', Rule::exists('brands', 'id')],
            'team_ids' => ['nullable', 'array'],
            'team_ids.*' => ['ulid', Rule::exists('teams', 'id')],
            'allow_remote_login' => ['nullable', 'boolean'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        $user = $this->route('user');

        if ($user instanceof User) {
            session()->flash('user_modal', $user->id);
        }

        parent::failedValidation($validator);
    }
}
