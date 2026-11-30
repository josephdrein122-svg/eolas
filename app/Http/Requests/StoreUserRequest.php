<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Support\AccessCatalogue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', User::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', Password::defaults()],
            'job_title' => ['nullable', 'string', 'max:120'],
            'role_id' => ['required', 'ulid', Rule::exists('roles', 'id')->where(fn ($query) => $query->whereIn('slug', AccessCatalogue::assignableRoleSlugs()))],
            'brand_ids' => ['required', 'array', 'min:1'],
            'brand_ids.*' => ['ulid', Rule::exists('brands', 'id')],
            'allow_remote_login' => ['nullable', 'boolean'],
        ];
    }
}
