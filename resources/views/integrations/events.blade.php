@extends('layouts.app')
@section('content')
    <div class="integration-desk">
    <p class="crumb"><a href="{{ route('integrations.index') }}">Integrations</a> › {{ $currentBrand?->name ?? 'This broker' }} › Events</p>
    <header class="page-header">
        <div>
            <h1>Integration events <x-info-tip>Imports from the GAP and Wedding quotation websites. Opening this page does not contact an insurer.</x-info-tip></h1>
            <p>Imports from the GAP and Wedding quotation websites. Open GI is not contacted.</p>
        </div>
        <div class="header-actions">
            <a class="btn" href="{{ route('integrations.index') }}">Providers</a>
        </div>
    </header>
    <section class="card card-pad">
        <form method="get" class="form-grid">
            <div class="field">
                <label for="status">Result</label>
                <select id="status" name="status">
                    <option value="">All</option>
                    @foreach ($statuses as $status)
                        <option value="{{ $status->value }}" @selected(request('status') === $status->value)>{{ $status->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="reconciliation">Reconciliation</label>
                <select id="reconciliation" name="reconciliation">
                    <option value="">All</option>
                    @foreach ($reconciliations as $reconciliation)
                        <option value="{{ $reconciliation->value }}" @selected(request('reconciliation') === $reconciliation->value)>{{ $reconciliation->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="provider">Source</label>
                <select id="provider" name="provider">
                    <option value="">All</option>
                    <option value="gap" @selected(request('provider') === 'gap')>GAP</option>
                    <option value="wedding" @selected(request('provider') === 'wedding')>Wedding</option>
                </select>
            </div>
            <div class="field"><label>&nbsp;</label><button class="btn btn-secondary" type="submit">Filter</button></div>
        </form>
    </section>
    <section class="card"><div class="table-wrap"><table>
        <thead><tr><th>Received</th><th>Source</th><th>Type</th><th>Result</th><th>Reconciliation</th><th>Customer</th><th>Quotation</th><th>Policy</th></tr></thead>
        <tbody>
        @forelse ($events as $event)
            <tr>
                <td><a href="{{ route('integrations.events.show', $event) }}">{{ $event->external_event_id }}</a><br><span class="muted">{{ uk_datetime($event->created_at) }}</span></td>
                <td>{{ $event->provider->label() }}</td>
                <td>{{ $event->event_type->label() }}</td>
                <td>{{ $event->status->label() }}</td>
                <td>{{ $event->reconciliation_status?->label() ?? '—' }}</td>
                <td>@if($event->customer)<a href="{{ route('customers.show', $event->customer) }}">{{ $event->customer->display_name }}</a>@else — @endif</td>
                <td>{{ $event->quotation?->reference ?? '—' }}</td>
                <td>{{ $event->policy?->policy_number ?? '—' }}</td>
            </tr>
        @empty
            <tr><td class="empty" colspan="8">No events have been received.</td></tr>
        @endforelse
        </tbody>
    </table></div></section>
    {{ $events->links() }}
    </div>
@endsection
