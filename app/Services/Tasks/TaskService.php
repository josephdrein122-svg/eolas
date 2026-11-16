<?php

namespace App\Services\Tasks;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\Task;
use App\Models\User;
use App\Notifications\StaffNotification;
use App\Services\ActivityRecorder;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TaskService
{
    public function __construct(private ActivityRecorder $activity) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?Customer $customer = null): Task
    {
        $brand = Brand::query()->findOrFail(Context::get('brand_id'));
        $assignee = $this->assignee($data['assigned_user_id'] ?? auth()->id(), $brand->id);

        return DB::transaction(function () use ($data, $customer, $brand, $assignee): Task {
            $task = Task::query()->create([
                'brand_id' => $brand->id,
                'customer_id' => $customer?->id ?? ($data['customer_id'] ?? null),
                'policy_id' => $data['policy_id'] ?? null,
                'quotation_id' => $data['quotation_id'] ?? null,
                'team_id' => $data['team_id'] ?? null,
                'assigned_user_id' => $assignee?->id,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'priority' => $data['priority'] ?? TaskPriority::Normal,
                'status' => TaskStatus::Open,
                'due_at' => $data['due_at'] ?? null,
            ]);

            $this->activity->record($task, 'task.created', 'Task created: '.$task->title, $task->customer_id);

            if ($assignee instanceof User) {
                $assignee->notify(new StaffNotification(
                    'Task assigned',
                    $task->title,
                    route('tasks.show', $task),
                ));
            }

            return $task;
        });
    }

    public function updateStatus(Task $task, TaskStatus $status): Task
    {
        $allowed = match ($task->status) {
            TaskStatus::Open => [TaskStatus::InProgress, TaskStatus::Waiting, TaskStatus::Completed, TaskStatus::Cancelled],
            TaskStatus::InProgress, TaskStatus::Waiting => [TaskStatus::Open, TaskStatus::InProgress, TaskStatus::Waiting, TaskStatus::Completed, TaskStatus::Cancelled],
            TaskStatus::Completed, TaskStatus::Cancelled => [],
        };

        if (! in_array($status, $allowed, true)) {
            throw ValidationException::withMessages([
                'status' => 'That status change is not available.',
            ]);
        }

        return DB::transaction(function () use ($task, $status): Task {
            $task->status = $status;

            if ($status === TaskStatus::Completed) {
                $task->completed_at = now();
                $task->completed_by = auth()->id();
            }

            $task->save();

            $this->activity->record($task, 'task.'.$status->value, 'Task marked '.$status->label().'.', $task->customer_id);

            return $task;
        });
    }

    private function assignee(?string $userId, string $brandId): ?User
    {
        if (! $userId) {
            return null;
        }

        $user = User::query()->find($userId);

        if (! $user || ! $user->canAccessBrand($brandId)) {
            throw ValidationException::withMessages([
                'assigned_user_id' => 'Assign the task to someone who can access this brand.',
            ]);
        }

        return $user;
    }
}
