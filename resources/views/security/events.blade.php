@extends('layouts.app')
@section('content')
    <div class="security-desk">
        <header class="page-header">
            <div>
                <p class="security-kicker">Security</p>
                <h1>Events</h1>
            </div>
            @include('security.partials.nav')
        </header>
        <section class="card">
            <div class="table-wrap">
                <table>
                    <thead><tr><th>When</th><th>Action</th><th>Result</th><th>Account</th><th>IP</th><th>Detail</th></tr></thead>
                    <tbody>
                        @forelse ($events as $event)
                            <tr>
                                <td>{{ $event->created_at->format('d M Y H:i') }}</td>
                                <td>{{ str_replace('_', ' ', $event->action) }}</td>
                                <td>{{ $event->result }}</td>
                                <td>{{ $event->email ?: '—' }}</td>
                                <td>{{ $event->ip_address ?: '—' }}</td>
                                <td>{{ $event->reason ?: '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6">No events.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $events->links() }}
        </section>
    </div>
@endsection
