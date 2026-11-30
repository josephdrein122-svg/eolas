@extends('layouts.app')
@section('content')
    <div class="integration-desk">
    <p class="crumb"><a href="{{ route('integrations.index') }}">Integrations</a> › <a href="{{ route('integrations.events.index') }}">Events</a> › {{ $event->external_event_id }}</p>
    <header class="page-header">
        <div>
            <h1>{{ $event->provider->label() }} {{ $event->event_type->label() }}</h1>
            <p>{{ $event->external_event_id }} · {{ $event->status->label() }} · {{ $event->reconciliation_status?->label() ?? 'Not reconciled' }}</p>
        </div>
        <a class="btn btn-secondary" href="{{ route('integrations.events.index') }}">All events</a>
    </header>
    @if ($event->error_message)
        <div class="banner">{{ $event->error_message }}</div>
    @endif
    <section class="card card-pad">
        <p><strong>Source website</strong><br>{{ $event->source_website ?: '—' }}</p>
        <p><strong>Sales channel</strong><br>{{ $event->sales_channel ?: '—' }}</p>
        <p><strong>Attempts</strong><br>{{ $event->attempt_count }}</p>
        <p><strong>BROOMS</strong><br>{{ $event->brooms_status ?: 'Not used' }}</p>
        @if ($event->customer)
            <p><strong>Customer</strong><br><a href="{{ route('customers.show', $event->customer) }}">{{ $event->customer->display_name }}</a></p>
        @endif
        @if ($event->quotation)
            <p><strong>Quotation</strong><br><a href="{{ route('quotations.show', $event->quotation) }}">{{ $event->quotation->reference }}</a></p>
        @endif
        @if ($event->policy)
            <p><strong>Policy</strong><br><a href="{{ route('policies.show', $event->policy) }}">{{ $event->policy->policy_number }}</a></p>
        @endif
        @if (auth()->user()->hasPermission('integrations.manage') && ($event->status->value === 'failed' || in_array($event->brooms_status, ['timeout', 'failed'], true)))
            <form method="post" action="{{ route('integrations.events.replay', $event) }}">
                @csrf
                <button class="btn btn-primary" type="submit">Process again</button>
            </form>
        @endif
    </section>
    <section class="card card-pad">
        <h2>Payload</h2>
        @include('partials.proposal', ['data' => $event->payload])
    </section>
    </div>
@endsection
