@extends('layouts.app')
@section('content')
    <div class="security-desk">
        <header class="page-header">
            <div>
                <p class="security-kicker">Security</p>
                <h1>Detection rules</h1>
            </div>
            @include('security.partials.nav')
        </header>
        <section class="card">
            @foreach ($rules as $rule)
                <form class="security-rule" method="post" action="{{ route('security.rules.update', $rule) }}">
                    @csrf
                    @method('PUT')
                    <div>
                        <strong>{{ $rule->title }}</strong>
                        <p>{{ $rule->description }}</p>
                    </div>
                    <label>Threshold<input type="number" name="threshold_count" min="1" max="10000" value="{{ $rule->threshold_count }}" required></label>
                    <label>Window (seconds)<input type="number" name="window_seconds" min="60" max="86400" value="{{ $rule->window_seconds }}" required></label>
                    <label class="access-lock"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked($rule->enabled)> Enabled</label>
                    <button class="btn" type="submit">Save</button>
                </form>
            @endforeach
        </section>
    </div>
@endsection
