@extends('layouts.app')
@section('content')
    <div class="insight-desk">
    <header class="page-header">
        <div>
            <p><a href="{{ route('automations.index') }}">Automation Studio</a></p>
            <h1>{{ $automation->name }}</h1>
            <p>{{ $automation->description }}</p>
        </div>
    </header>
    @if (session('status'))<p class="quote-save" role="status">{{ session('status') }}</p>@endif
    <form class="insight-panel insight-form" method="post" action="{{ route('automations.update', $automation) }}">
        @csrf
        @method('PUT')
        <label>Name<input name="name" value="{{ $automation->name }}" required></label>
        <label>Description<textarea name="description">{{ $automation->description }}</textarea></label>
        <label>Status<select name="status">@foreach (App\Enums\AutomationStatus::cases() as $status)<option value="{{ $status->value }}" @selected($automation->status === $status)>{{ $status->label() }}</option>@endforeach</select></label>
        <label>Trigger<select name="trigger_key">@foreach ($triggers as $value => $label)<option value="{{ $value }}" @selected($automation->trigger_key === $value)>{{ $label }}</option>@endforeach</select></label>
        <label>Hours<input type="number" name="hours" value="{{ $automation->trigger_config['hours'] ?? 24 }}" min="1"></label>
        <label>Days<input type="number" name="days" value="{{ $automation->trigger_config['days'] ?? 7 }}" min="1"></label>
        <label>Delay minutes<input type="number" name="delay_minutes" value="{{ $automation->delay_minutes }}" min="0"></label>
        <input type="hidden" name="conditions_operator" value="{{ $automation->conditions['operator'] ?? 'and' }}">
        @forelse ($automation->conditions['rules'] ?? [] as $rule)
            <input type="hidden" name="condition_field[]" value="{{ $rule['field'] ?? '' }}">
            <input type="hidden" name="condition_operator[]" value="{{ $rule['operator'] ?? 'eq' }}">
            <input type="hidden" name="condition_value[]" value="{{ $rule['value'] ?? '' }}">
        @empty
            <input type="hidden" name="condition_field[]" value="">
        @endforelse
        @foreach ($automation->actions as $action)
            <label>{{ str_replace('_', ' ', $action['type']) }}<input name="action_title[]" value="{{ $action['title'] ?? '' }}"><input type="hidden" name="action_type[]" value="{{ $action['type'] }}"></label>
        @endforeach
        <button class="btn btn-primary" type="submit">Save workflow</button>
    </form>
    <section class="insight-panel">
        <h2>Test with a stored quotation</h2>
        <p>Preview does not create a task or send a message.</p>
        <form method="post" action="{{ route('automations.test', $automation) }}">
            @csrf
            <label>Quotation id<input name="quotation_id" required value="{{ old('quotation_id') }}"></label>
            <button class="btn" type="submit">Test automation</button>
        </form>
        @if (is_array($preview))
            <h3>Preview</h3>
            <p>Trigger {{ $preview['trigger_matched'] ? 'matched' : 'did not match' }}. {{ $preview['reason'] }}</p>
            <ul>
                @foreach ($preview['conditions']['rules'] ?? [] as $rule)
                    <li>{{ ($rule['passed'] ?? false) ? 'Passed' : 'Failed' }}: {{ $rule['reason'] ?? '' }}</li>
                @endforeach
            </ul>
            <ul>@foreach ($preview['actions'] as $action)<li>{{ $action['result'] }}</li>@endforeach</ul>
        @endif
    </section>
    <section class="insight-panel">
        <h2>Execution history</h2>
        @forelse ($runs as $run)
            <p>{{ $run->occurred_at?->timezone(config('eolas.display_timezone'))->format('d/m/Y H:i') }} · {{ $run->status }} · {{ $run->error }}</p>
        @empty
            <p class="insight-empty">This workflow has not run.</p>
        @endforelse
    </section>
    </div>
@endsection
