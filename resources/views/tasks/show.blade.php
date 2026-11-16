@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>{{ $task->title }}</h1><p>{{ $task->priority->label() }} priority · {{ $task->status->label() }}</p></div></header>
    <section class="card card-pad">
        <p>{{ $task->description ?: 'No description.' }}</p>
        <p class="muted">Due {{ uk_datetime($task->due_at) }} · {{ $task->assignee?->name ?? 'Unassigned' }} · {{ $task->customer?->display_name ?? 'No customer' }}</p>
        @can('update', $task)
            <form method="post" action="{{ route('tasks.status', $task) }}" data-task-status>
                @csrf
                @method('PATCH')
                <label for="status">Status</label>
                <select id="status" name="status">
                    @foreach ($statuses as $status)
                        <option value="{{ $status->value }}" @selected($task->status === $status)>{{ $status->label() }}</option>
                    @endforeach
                </select>
            </form>
        @endcan
    </section>
@endsection
