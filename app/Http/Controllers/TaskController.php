<?php

namespace App\Http\Controllers;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Http\Requests\StoreTaskRequest;
use App\Http\Requests\UpdateTaskRequest;
use App\Models\Customer;
use App\Models\MailboxMessage;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use App\Services\Tasks\TaskService;
use App\Support\PageSize;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;

class TaskController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Task::class);
        $scope = $request->string('scope')->toString() ?: 'mine';
        $filter = $request->string('status')->toString();
        $user = $request->user();
        $zone = (string) config('eolas.display_timezone', 'Europe/London');
        $start = CarbonImmutable::now($zone)->startOfDay();
        $end = CarbonImmutable::now($zone)->endOfDay();
        $closed = [TaskStatus::Completed->value, TaskStatus::Cancelled->value];
        $counts = Task::query()->selectRaw(
            'sum(case when status not in (?, ?) and due_at between ? and ? then 1 else 0 end) as due_today,
             sum(case when status not in (?, ?) and due_at < ? then 1 else 0 end) as overdue,
             sum(case when status not in (?, ?) and due_at > ? then 1 else 0 end) as upcoming,
             sum(case when status = ? then 1 else 0 end) as completed',
            [
                $closed[0], $closed[1], $start, $end,
                $closed[0], $closed[1], now(),
                $closed[0], $closed[1], $end,
                TaskStatus::Completed->value,
            ],
        )->first();

        $sortable = ['title' => 'title', 'status' => 'status', 'priority' => 'priority', 'due_at' => 'due_at'];
        $sort = $sortable[$request->string('sort')->toString()] ?? 'due_at';
        $direction = $request->string('dir')->toString() === 'desc' ? 'desc' : 'asc';

        $tasks = Task::query()
            ->with(['customer', 'assignee', 'team', 'quotation', 'esignPack', 'underwriterSubmission.organisation'])
            ->when($scope === 'mine', fn ($query) => $query->where('assigned_user_id', $user->id))
            ->when($scope === 'team', function ($query) use ($user): void {
                $teamIds = $user->teams()->pluck('teams.id');
                $query->whereIn('team_id', $teamIds);
            })
            ->when($filter === 'overdue', function ($query): void {
                $query->whereNotIn('status', [TaskStatus::Completed, TaskStatus::Cancelled])
                    ->whereNotNull('due_at')
                    ->where('due_at', '<', now());
            })
            ->when($filter === 'today', function ($query) use ($start, $end): void {
                $query->whereNotIn('status', [TaskStatus::Completed, TaskStatus::Cancelled])
                    ->whereBetween('due_at', [$start, $end]);
            })
            ->when($filter === 'upcoming', function ($query) use ($end): void {
                $query->whereNotIn('status', [TaskStatus::Completed, TaskStatus::Cancelled])
                    ->where('due_at', '>', $end);
            })
            ->when($filter === 'completed', fn ($query) => $query->where('status', TaskStatus::Completed))
            ->when(! in_array($filter, ['overdue', 'today', 'upcoming', 'completed'], true), function ($query): void {
                $query->whereNotIn('status', [TaskStatus::Completed, TaskStatus::Cancelled]);
            })
            ->orderByRaw('case when '.$sort.' is null then 1 else 0 end')
            ->orderBy($sort, $direction)
            ->paginate(PageSize::from($request))
            ->withQueryString();
        $brandId = Context::get('brand_id');
        $agents = is_string($brandId) && $brandId !== '' && $user->hasPermission('tasks.manage')
            ? User::query()->whereHas('brands', fn ($query) => $query->where('brands.id', $brandId))->orderBy('name')->get(['id', 'name'])
            : collect();

        return view('tasks.index', [
            'tasks' => $tasks,
            'scope' => $scope,
            'filter' => $filter,
            'counts' => [
                'today' => (int) ($counts->due_today ?? 0),
                'overdue' => (int) ($counts->overdue ?? 0),
                'upcoming' => (int) ($counts->upcoming ?? 0),
                'completed' => (int) ($counts->completed ?? 0),
            ],
            'agents' => $agents,
        ]);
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
        $task->load(['customer', 'assignee', 'team', 'policy', 'quotation', 'esignPack', 'notes.author', 'underwriterSubmission.organisation', 'underwriterSubmission.contact']);
        $mailboxMessage = MailboxMessage::query()->with(['underwriterSubmission.organisation', 'responseExtraction'])->where('task_id', $task->id)->first();
        $brandId = Context::get('brand_id');
        $viewer = request()->user();
        $agents = is_string($brandId) && $brandId !== '' && $viewer?->hasPermission('tasks.manage') === true
            ? User::query()->whereHas('brands', fn ($query) => $query->where('brands.id', $brandId))->orderBy('name')->get(['id', 'name'])
            : collect();

        return view('tasks.show', [
            'task' => $task,
            'statuses' => TaskStatus::cases(),
            'agents' => $agents,
            'mailboxMessage' => $mailboxMessage,
        ]);
    }

    public function reschedule(Request $request, Task $task, TaskService $tasks): RedirectResponse
    {
        $this->authorize('update', $task);
        $validated = $request->validate([
            'due_on' => ['required', 'date_format:Y-m-d'],
        ]);
        $tasks->reschedule($task, $validated['due_on']);

        return back()->with('status', 'Task rescheduled.');
    }

    public function note(Request $request, Task $task, TaskService $tasks): RedirectResponse
    {
        $this->authorize('update', $task);
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ]);
        $tasks->note($task, $request->user(), $validated['body']);

        return back()->with('status', 'Note added.');
    }

    public function reassign(Request $request, Task $task, TaskService $tasks): RedirectResponse
    {
        $this->authorize('update', $task);
        $validated = $request->validate([
            'assigned_user_id' => ['required', 'string'],
        ]);
        $tasks->reassign($task, $validated['assigned_user_id']);

        return back()->with('status', 'Task reassigned.');
    }

    public function updateStatus(UpdateTaskRequest $request, Task $task, TaskService $tasks): RedirectResponse
    {
        $tasks->updateStatus($task, TaskStatus::from($request->validated('status')));

        return back()->with('status', 'Task updated.');
    }
}
