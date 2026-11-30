@extends('layouts.app')
@section('content')
    <div class="insight-desk">
    <header class="page-header">
        <div>
            <h1>Automation Studio</h1>
            <p>Workflows run on stored events and the hourly check. They do not send customer email or bind cover. Starter workflows are drafts until a manager activates them.</p>
        </div>
    </header>
    @if (session('status'))<p class="quote-save" role="status">{{ session('status') }}</p>@endif
    <section class="insight-panel">
        <h2>Workflows</h2>
        <div class="insight-list">
            @forelse ($automations as $automation)
                <article class="insight-opportunity">
                    <header>
                        <h3><a href="{{ route('automations.edit', $automation) }}">{{ $automation->name }}</a></h3>
                        <span class="status-pill">{{ $automation->status->label() }}</span>
                    </header>
                    <p>{{ $triggers[$automation->trigger_key] ?? $automation->trigger_key }} · {{ $automation->runs_count }} runs</p>
                    <p class="insight-meta">Last run: {{ $automation->last_run_at?->timezone(config('eolas.display_timezone'))->format('d/m/Y H:i') ?? 'Not run' }}. Next check: {{ $automation->next_check_at?->timezone(config('eolas.display_timezone'))->format('d/m/Y H:i') ?? 'When the trigger occurs' }}.</p>
                    <ol class="insight-steps">
                        <li>When {{ $triggers[$automation->trigger_key] ?? $automation->trigger_key }}</li>
                        <li>{{ ($automation->conditions['operator'] ?? 'and') === 'or' ? 'Any' : 'All' }} of {{ count($automation->conditions['rules'] ?? []) }} conditions</li>
                        @if ($automation->delay_minutes > 0)<li>Wait {{ $automation->delay_minutes }} minutes</li>@endif
                        @foreach ($automation->actions as $action)<li>Then {{ str_replace('_', ' ', $action['type']) }}</li>@endforeach
                    </ol>
                </article>
            @empty
                <p class="insight-empty">No workflows are stored.</p>
            @endforelse
        </div>
    </section>
    <section class="insight-panel">
        <h2>New workflow</h2>
        <form class="insight-form" method="post" action="{{ route('automations.store') }}">
            @csrf
            <label>Name<input name="name" required maxlength="160"></label>
            <label class="is-wide">Description<textarea name="description" maxlength="1000"></textarea></label>
            <label>Trigger<select name="trigger_key">@foreach ($triggers as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></label>
            <label>Hours for an unsold wait<input type="number" name="hours" value="24" min="1"></label>
            <label>Days for overdue or renewal<input type="number" name="days" value="7" min="1"></label>
            <label>Delay in minutes<input type="number" name="delay_minutes" value="0" min="0"></label>
            <label>Conditions<select name="conditions_operator"><option value="and">All conditions</option><option value="or">Any condition</option></select></label>
            <label class="is-wide">Condition
                <span>
                    <select name="condition_field[]"><option value="">None</option>@foreach (['product','insurer','scheme','agent','team','status','premium','days_since','follow_up','approval_status','document_status'] as $field)<option value="{{ $field }}">{{ str_replace('_', ' ', $field) }}</option>@endforeach</select>
                    <select name="condition_operator[]"><option value="eq">is</option><option value="neq">is not</option><option value="gte">at least</option><option value="lte">at most</option></select>
                    <input name="condition_value[]">
                </span>
            </label>
            <label>Action<select name="action_type[]"><option value="create_task">Create task</option><option value="notify">Internal notification</option><option value="activity">Add activity</option><option value="mark_follow_up">Mark for follow-up</option><option value="draft_email">Prepare an email draft</option><option value="add_recovery">Add to Quote Recovery</option><option value="escalate_task">Escalate a task</option></select></label>
            <label>Action title<input name="action_title[]" value="Follow up &#123;&#123;reference&#125;&#125;"></label>
            <button class="btn btn-primary" type="submit">Save draft</button>
        </form>
    </section>
    </div>
@endsection
