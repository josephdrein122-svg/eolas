<?php

namespace App\Http\Controllers;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Http\Requests\StoreTaskRequest;
use App\Http\Requests\UpdateTaskRequest;
use App\Models\Customer;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use App\Services\Tasks\TaskService;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TaskController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Task::class);
        $scope = $request->string('scope')->toString() ?: 'mine';
        $user = $request->user();

        $sortable = ['title' => 'title', 'status' => 'status', 'priority' => 'priority', 'due_at' => 'due_at'];
        $sort = $sortable[$request->string('sort')->toString()] ?? 'due_at';
        $direction = $request->string('dir')->toString() === 'desc' ? 'desc' : 'asc';

        $tasks = Task::query()
            ->with(['customer', 'assignee', 'team'])
            ->when($scope === 'mine', fn ($query) => $query->where('assigned_user_id', $user->id))
            ->when($scope === 'team', function ($query) use ($user): void {
                $teamIds = $user->teams()->pluck('teams.id');
                $query->whereIn('team_id', $teamIds);
            })
            ->when($request->string('status')->toString() === 'overdue', function ($query): void {
                $query->whereNotIn('status', [TaskStatus::Completed, TaskStatus::Cancelled])
                    ->whereNotNull('due_at')
                    ->where('due_at', '<', now());
            })
            ->orderByRaw('case when '.$sort.' is null then 1 else 0 end')
            ->orderBy($sort, $direction)
            ->paginate(PageSize::from($request))
            ->withQueryString();

        return view('tasks.index', ['tasks' => $tasks, 'scope' => $scope]);
    }

    public function create(): View
    {
        $this->authorize('create', Task::class);

        return view('tasks.create', [
            'customers' => Customer::query()->orderBy('display_name')->limit(200)->get(),
            'users' => User::query()->orderBy('name')->get(),
            'teams' => Team::query()->orderBy('name')->get(),
            'priorities' => TaskPriority::cases(),
        ]);
    }

    public function store(StoreTaskRequest $request, TaskService $tasks): RedirectResponse
    {
        $customer = $request->filled('customer_id')
            ? Customer::query()->findOrFail($request->validated('customer_id'))
            : null;

        $task = $tasks->create($request->validated(), $customer);

        return redirect()->route('tasks.show', $task)->with('status', 'Task created.');
    }

    public function show(Task $task): View
    {
        $this->authorize('view', $task);
        $task->load(['customer', 'assignee', 'team', 'policy', 'quotation']);

        return view('tasks.show', ['task' => $task, 'statuses' => TaskStatus::cases()]);
    }

    public function updateStatus(UpdateTaskRequest $request, Task $task, TaskService $tasks): RedirectResponse
    {
        $tasks->updateStatus($task, TaskStatus::from($request->validated('status')));

        return back()->with('status', 'Task updated.');
    }
}
