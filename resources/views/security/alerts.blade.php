@extends('layouts.app')
@section('content')
    <div class="security-desk">
        <header class="page-header">
            <div>
                <p class="security-kicker">Security</p>
                <h1>Alerts</h1>
            </div>
            @include('security.partials.nav')
        </header>
        <section class="card">
            <div class="table-wrap">
                <table>
                    <thead><tr><th>When</th><th>Severity</th><th>Alert</th><th>Account</th><th>IP</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse ($alerts as $alert)
                            <tr>
                                <td>{{ $alert->created_at->format('d M Y H:i') }}</td>
                                <td><span class="security-sev is-{{ strtolower($alert->severity) }}">{{ $alert->severity }}</span></td>
                                <td><strong>{{ $alert->title }}</strong><div class="is-muted">{{ $alert->description }}</div></td>
                                <td>{{ $alert->email ?: '—' }}</td>
                                <td>{{ $alert->ip_address ?: '—' }}</td>
                                <td>
                                    <form method="post" action="{{ route('security.alerts.update', $alert) }}">
                                        @csrf
                                        @method('PUT')
                                        <select name="status" aria-label="Alert status" onchange="this.form.submit()">
                                            @foreach (['OPEN', 'INVESTIGATING', 'RESOLVED', 'FALSE_POSITIVE'] as $status)
                                                <option value="{{ $status }}" @selected($alert->status === $status)>{{ str_replace('_', ' ', $status) }}</option>
                                            @endforeach
                                        </select>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6">No alerts.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $alerts->links() }}
        </section>
    </div>
@endsection
