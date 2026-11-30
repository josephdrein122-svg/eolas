<?php

namespace App\Services\Tasks;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\Task;
use App\Models\TaskNote;
use App\Models\User;
use App\Notifications\StaffNotification;
use App\Services\ActivityRecorder;
use Carbon\CarbonImmutable;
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

    public function reschedule(Task $task, string $date): Task
    {
        if (in_array($task->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
            throw ValidationException::withMessages([
                'due_on' => 'A completed task cannot be rescheduled.',
            ]);
        }

        $zone = (string) config('eolas.display_timezone', 'Europe/London');
        $due = CarbonImmutable::createFromFormat('!Y-m-d', $date, $zone);

        if (! $due instanceof CarbonImmutable) {
            throw ValidationException::withMessages([
                'due_on' => 'Enter a valid due date.',
            ]);
        }

        return DB::transaction(function () use ($task, $due): Task {
            $task->due_at = $due->startOfDay();
            $task->save();
            $this->activity->record($task, 'task.rescheduled', 'Task rescheduled to '.$due->format('d/m/Y').'.', $task->customer_id);

            return $task;
        });
    }

    public function note(Task $task, User $author, string $body): TaskNote
    {
        return DB::transaction(function () use ($task, $author, $body): TaskNote {
            $note = $task->notes()->create([
                'user_id' => $author->id,
                'body' => $body,
            ]);
            $this->activity->record($task, 'task.note', 'Note added to '.$task->title.'.', $task->customer_id);

            return $note;
        });
    }

    public function reassign(Task $task, string $userId): Task
    {
        if (in_array($task->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
            throw ValidationException::withMessages([
                'assigned_user_id' => 'A completed task cannot be reassigned.',
            ]);
        }

        $assignee = $this->assignee($userId, $task->brand_id);

        if (! $assignee instanceof User) {
            throw ValidationException::withMessages([
                'assigned_user_id' => 'Choose an agent who can access this brand.',
            ]);
        }

        return DB::transaction(function () use ($task, $assignee): Task {
            $task->assigned_user_id = $assignee->id;
            $task->save();
            $this->activity->record($task, 'task.reassigned', 'Task reassigned to '.$assignee->name.'.', $task->customer_id);
            $assignee->notify(new StaffNotification(
                'Task assigned',
                $task->title,
                route('tasks.show', $task),
            ));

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
