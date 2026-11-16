@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div><h1>Tasks</h1><p>Individual and team work for {{ $currentBrand->name }}.</p></div>
        @can('create', App\Models\Task::class)
            <a class="btn btn-primary" href="{{ route('tasks.create') }}">New task</a>
        @endcan
    </header>
    <nav class="filters">
        <a href="{{ route('tasks.index', ['scope' => 'mine']) }}" @class(['active' => $scope === 'mine'])>My tasks</a>
        <a href="{{ route('tasks.index', ['scope' => 'team']) }}" @class(['active' => $scope === 'team'])>Team tasks</a>
        <a href="{{ route('tasks.index', ['scope' => 'all']) }}" @class(['active' => $scope === 'all'])>All</a>
        <a href="{{ route('tasks.index', ['scope' => $scope, 'status' => 'overdue']) }}" @class(['active' => request('status') === 'overdue'])>Overdue</a>
        <a href="{{ route('tasks.index', array_filter(['scope' => $scope, 'status' => request('status'), 'sort' => 'due_at', 'dir' => request('sort') === 'due_at' && request('dir') !== 'desc' ? 'desc' : 'asc'])) }}">Due date</a>
        <a href="{{ route('tasks.index', array_filter(['scope' => $scope, 'status' => request('status'), 'sort' => 'priority', 'dir' => request('sort') === 'priority' && request('dir') !== 'desc' ? 'desc' : 'asc'])) }}">Priority</a>
    </nav>
    <section class="card">@include('partials.task-table', ['tasks' => $tasks]){{ $tasks->links() }}</section>
@endsection
