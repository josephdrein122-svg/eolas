@extends('layouts.app')
@section('content')
    <div class="security-desk">
        <header class="page-header">
            <div>
                <p class="security-kicker">Security</p>
                <h1>Security dashboard</h1>
            </div>
            @include('security.partials.nav')
        </header>
        <section class="card">
            <div class="security-status-head">
                <h2>Security status</h2>
                <form method="get" action="{{ route('security.index') }}">
                    <select name="period" aria-label="Period" onchange="this.form.submit()">
                        <option value="1h" @selected($period === '1h')>Last hour</option>
                        <option value="24h" @selected($period === '24h')>Last 24 hours</option>
                        <option value="7d" @selected($period === '7d')>Last 7 days</option>
                        <option value="30d" @selected($period === '30d')>Last 30 days</option>
                    </select>
                </form>
            </div>
            <div class="security-app">
                <div>
                    <strong>Eòlas</strong>
                    <span>Sign-in events, location blocks and open alerts for this period.</span>
                </div>
                <span @class(['security-pill', 'is-normal' => $status === 'Normal', 'is-elevated' => $status === 'Elevated', 'is-high' => $status === 'High Risk', 'is-critical' => $status === 'Critical'])>{{ $status }}</span>
            </div>
        </section>
        <div class="security-metrics">
            @foreach ($metrics as $metric)
                <article>
                    <span>{{ $metric['label'] }}</span>
                    <strong>{{ number_format($metric['value']) }}</strong>
                </article>
            @endforeach
        </div>
        <div class="security-split">
            <section class="card">
                <h2>Recent alerts</h2>
                @forelse ($alerts as $alert)
                    <a class="security-row" href="{{ route('security.alerts') }}">
                        <span class="security-sev is-{{ strtolower($alert->severity) }}">{{ $alert->severity }}</span>
                        <strong>{{ $alert->title }}</strong>
                        <span>{{ $alert->status }} · {{ $alert->created_at->diffForHumans() }}</span>
                    </a>
                @empty
                    <p class="is-muted">No alerts yet.</p>
                @endforelse
            </section>
            <section class="card">
                <h2>Recent events</h2>
                @forelse ($recent as $event)
                    <a class="security-row" href="{{ route('security.events') }}">
                        <strong>{{ str_replace('_', ' ', $event->action) }}</strong>
                        <span>{{ $event->email ?: 'Unknown account' }} · {{ $event->ip_address ?: 'No IP' }} · {{ $event->created_at->diffForHumans() }}</span>
                    </a>
                @empty
                    <p class="is-muted">No security events yet.</p>
                @endforelse
            </section>
        </div>
    </div>
@endsection
