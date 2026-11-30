@extends('layouts.app')
@section('content')
    <div class="work-desk">
        <header class="page-header">
            <div>
                <h1>My Tasks <x-info-tip>Work assigned for {{ $currentBrand->name }}.</x-info-tip></h1>
                <p>Tasks for {{ $currentBrand->name }}.</p>
            </div>
            @can('create', App\Models\Task::class)
                <a class="btn btn-primary" href="{{ route('tasks.create') }}">+ New task</a>
            @endcan
        </header>
        <section class="work-kpis" aria-label="Task summary">
            <a href="{{ route('tasks.index', ['scope' => $scope, 'status' => 'today']) }}" @class(['is-selected' => $filter === 'today'])>
                <span>Due today <i class="work-dot is-amber"></i></span>
                <strong>{{ $counts['today'] }}</strong>
            </a>
            <a href="{{ route('tasks.index', ['scope' => $scope, 'status' => 'overdue']) }}" @class(['is-selected' => $filter === 'overdue'])>
                <span>Overdue <i class="work-dot is-red"></i></span>
                <strong>{{ $counts['overdue'] }}</strong>
            </a>
            <a href="{{ route('tasks.index', ['scope' => $scope, 'status' => 'upcoming']) }}" @class(['is-selected' => $filter === 'upcoming'])>
                <span>Upcoming <i class="work-dot is-slate"></i></span>
                <strong>{{ $counts['upcoming'] }}</strong>
            </a>
            <a href="{{ route('tasks.index', ['scope' => $scope, 'status' => 'completed']) }}" @class(['is-selected' => $filter === 'completed'])>
                <span>Completed <i class="work-dot is-green"></i></span>
                <strong>{{ $counts['completed'] }}</strong>
            </a>
        </section>
        <nav class="work-pills" aria-label="Task filters">
            <a href="{{ route('tasks.index', ['scope' => 'all']) }}" @class(['active' => $scope === 'all' && $filter === ''])>All tasks</a>
            <a href="{{ route('tasks.index', ['scope' => 'mine']) }}" @class(['active' => $scope === 'mine' && $filter === ''])>My tasks</a>
            <a href="{{ route('tasks.index', ['scope' => 'team']) }}" @class(['active' => $scope === 'team' && $filter === ''])>Assigned to my team</a>
            <a href="{{ route('tasks.index', ['scope' => $scope, 'status' => 'overdue']) }}" @class(['active' => $filter === 'overdue'])>Overdue</a>
            <a href="{{ route('tasks.index', ['scope' => $scope, 'status' => 'today']) }}" @class(['active' => $filter === 'today'])>Due today</a>
            <a href="{{ route('tasks.index', ['scope' => $scope, 'status' => 'completed']) }}" @class(['active' => $filter === 'completed'])>Completed</a>
        </nav>
        <section class="work-list">
            @forelse ($tasks as $task)
                @php
                    $zone = config('eolas.display_timezone', 'Europe/London');
                    $due = $task->due_at?->timezone($zone);
                    $dueLabel = $due === null
                        ? 'No due date'
                        : ($due->isToday() ? 'Due today' : ($due->isTomorrow() ? 'Due tomorrow' : 'Due '.$due->format('d/m/Y')));
                    $enquiry = $task->underwriterSubmission;
                    $type = $enquiry ? 'Underwriter follow-up' : ($task->esign_pack_id ? 'Policy setup' : 'Task');
                    $statusLabel = $task->isOverdue() ? 'Overdue' : $task->status->label();
                    $statusDot = $task->status->value === 'completed' ? 'is-green' : ($task->isOverdue() ? 'is-red' : 'is-amber');
                @endphp
                <article class="work-row">
                    <div class="work-main">
                        <h2><a href="{{ route('tasks.show', $task) }}">{{ $task->title }}</a></h2>
                        <p>
                            @if ($task->quotation)
                                <a href="{{ route('quotations.show', $task->quotation) }}">{{ $task->quotation->reference }}</a>
                            @elseif ($task->customer)
                                {{ $task->customer->display_name }}
                            @else
                                No related record
                            @endif
                            · {{ $dueLabel }}
                            @if ($enquiry)
                                · Awaiting underwriter response
                            @endif
                        </p>
                    </div>
                    <div class="work-side">
                        <div class="work-chips">
                            <span>{{ $type }}</span>
                            <span>{{ $task->assignee?->name ?: ($task->team?->name ?: 'Unassigned') }}</span>
                            <span>
                                @if (in_array($task->priority->value, ['urgent', 'high'], true))
                                    <i @class(['work-dot', 'is-red' => $task->priority->value === 'urgent', 'is-amber' => $task->priority->value === 'high'])></i>
                                @endif
                                {{ $task->priority->label() }}
                            </span>
                            <span><i @class(['work-dot', $statusDot])></i>{{ $statusLabel }}</span>
                        </div>
                        <div class="work-icons">
                            <a class="icon-btn" data-action="open" data-tooltip="Open" href="{{ route('tasks.show', $task) }}" aria-label="Open"><x-line-icon name="open" /><span class="sr-only">Open</span></a>
                            @if ($task->quotation)
                                <a class="icon-btn" data-action="quote" data-tooltip="Quotation" href="{{ route('quotations.show', $task->quotation) }}" aria-label="Quotation"><x-line-icon name="document" /><span class="sr-only">Quotation</span></a>
                            @endif
                            @if ($enquiry)
                                <a class="icon-btn" data-action="enquiry" data-tooltip="Enquiry" href="{{ route('quotations.show', $task->quotation) }}#enquiry-{{ $enquiry->id }}" aria-label="Enquiry"><x-line-icon name="mail" /><span class="sr-only">Enquiry</span></a>
                            @endif
                            @can('update', $task)
                                @if (! in_array($task->status->value, ['completed', 'cancelled'], true))
                                    <form method="post" action="{{ route('tasks.status', $task) }}" onsubmit="return confirm('Mark this task complete?')">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="status" value="completed">
                                        <button class="icon-btn" data-action="complete" data-tooltip="Complete" type="submit" aria-label="Complete"><x-line-icon name="complete" /><span class="sr-only">Complete</span></button>
                                    </form>
                                    <details>
                                        <summary class="icon-btn" data-action="reschedule" data-tooltip="Reschedule" aria-label="Reschedule"><x-line-icon name="calendar" /><span class="sr-only">Reschedule</span></summary>
                                        <form method="post" action="{{ route('tasks.reschedule', $task) }}">
                                            @csrf
                                            @method('PATCH')
                                            <label class="field"><span class="sr-only">New due date</span><input type="date" name="due_on" value="{{ $due?->toDateString() }}" required></label>
                                            <button class="btn" type="submit">Save date</button>
                                        </form>
                                    </details>
                                    <details>
                                        <summary class="icon-btn" data-action="note" data-tooltip="Note" aria-label="Note"><x-line-icon name="note" /><span class="sr-only">Note</span></summary>
                                        <form method="post" action="{{ route('tasks.note', $task) }}">
                                            @csrf
                                            <label class="field"><span class="sr-only">Note</span><textarea name="body" rows="2" maxlength="2000" required></textarea></label>
                                            <button class="btn" type="submit">Add note</button>
                                        </form>
                                    </details>
                                    @if ($agents->isNotEmpty())
                                        <details>
                                            <summary class="icon-btn" data-action="reassign" data-tooltip="Reassign" aria-label="Reassign"><x-line-icon name="reassign" /><span class="sr-only">Reassign</span></summary>
                                            <form method="post" action="{{ route('tasks.reassign', $task) }}" onsubmit="return confirm('Reassign this task?')">
                                                @csrf
                                                @method('PATCH')
                                                <label class="field"><span class="sr-only">Agent</span><select name="assigned_user_id" required>
                                                    @foreach ($agents as $agent)
                                                        <option value="{{ $agent->id }}" @selected($agent->id === $task->assigned_user_id)>{{ $agent->name }}</option>
                                                    @endforeach
                                                </select></label>
                                                <button class="btn" type="submit">Save</button>
                                            </form>
                                        </details>
                                    @endif
                                @endif
                            @endcan
                        </div>
                    </div>
                </article>
            @empty
                <p class="empty-state">Nothing in this list.</p>
            @endforelse
        </section>
        {{ $tasks->links() }}
    </div>
@endsection
