@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>New task <x-info-tip>The task is created for the brand you are working in.</x-info-tip></h1></div></header>
    <form class="card card-pad" method="post" action="{{ route('tasks.store') }}">
        @csrf
        <div class="field"><label for="title">Title</label><input id="title" name="title" value="{{ old('title') }}" required></div>
        <div class="field"><label for="description">Description</label><textarea id="description" name="description" rows="4">{{ old('description') }}</textarea></div>
        <div class="form-grid">
            <div class="field"><label>Priority</label><select name="priority">@foreach ($priorities as $priority)<option value="{{ $priority->value }}">{{ $priority->label() }}</option>@endforeach</select></div>
            <div class="field"><label>Due</label><input type="datetime-local" name="due_at" value="{{ old('due_at') }}"></div>
            <div class="field"><label>Customer</label><select name="customer_id"><option value="">None</option>@foreach ($customers as $customer)<option value="{{ $customer->id }}" @selected(old('customer_id', request('customer')) == $customer->id)>{{ $customer->display_name }}</option>@endforeach</select></div>
            <div class="field"><label>Assign to</label><select name="assigned_user_id"><option value="">Unassigned</option>@foreach ($users as $user)<option value="{{ $user->id }}" @selected((string) old('assigned_user_id', auth()->id()) === (string) $user->id)>{{ $user->name }}</option>@endforeach</select></div>
            @if (request()->filled('quotation'))
                <input type="hidden" name="quotation_id" value="{{ request('quotation') }}">
            @endif
            <div class="field"><label>Team</label><select name="team_id"><option value="">No team</option>@foreach ($teams as $team)<option value="{{ $team->id }}">{{ $team->name }}</option>@endforeach</select></div>
        </div>
        <button class="btn btn-primary" type="submit">Create task</button>
    </form>
@endsection
