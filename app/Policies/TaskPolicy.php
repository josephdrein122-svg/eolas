<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;

class TaskPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('tasks.view');
    }

    public function view(User $user, Task $task): bool
    {
        return $user->hasPermission('tasks.view') && $user->canAccessBrand($task->brand_id);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('tasks.manage');
    }

    public function update(User $user, Task $task): bool
    {
        return $user->hasPermission('tasks.manage') && $user->canAccessBrand($task->brand_id);
    }
}
