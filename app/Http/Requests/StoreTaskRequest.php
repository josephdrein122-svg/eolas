<?php

namespace App\Http\Requests;

use App\Enums\TaskPriority;
use App\Models\Task;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Task::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'priority' => ['required', Rule::enum(TaskPriority::class)],
            'due_at' => ['nullable', 'date'],
            'assigned_user_id' => ['nullable', 'ulid'],
            'team_id' => ['nullable', 'ulid'],
            'customer_id' => ['nullable', 'ulid'],
            'policy_id' => ['nullable', 'ulid'],
            'quotation_id' => ['nullable', 'ulid'],
        ];
    }
}
