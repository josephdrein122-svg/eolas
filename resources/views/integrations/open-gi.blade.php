@extends('layouts.app')
@section('content')
    <div class="integration-desk">
    <p class="crumb"><a href="{{ route('integrations.index') }}">Integrations</a> › {{ $currentBrand?->name ?? 'This broker' }} › Open GI transfer</p>
    <header class="page-header">
        <div>
            <h1>Open GI transfer <x-info-tip>Readiness for OpenInterchange create-apm. This page does not send a request.</x-info-tip></h1>
            <p>Open GI transfer for this broker.</p>
        </div>
        <div class="header-actions">
        <a class="btn" href="{{ route('integrations.index') }}">Integrations</a>
        @if (auth()->user()->hasPermission('integrations.manage'))
            <a class="btn" href="{{ route('open-gi-test.create') }}">Historical lookup</a>
        @endif
        </div>
    </header>
    <section class="card">
        <dl class="policy-facts">
            <div><dt>Branch</dt><dd>{{ $readiness['branch'] }}</dd></div>
            <div><dt>Queue</dt><dd>{{ $readiness['queue'] }}</dd></div>
            <div><dt>Message type</dt><dd>{{ $readiness['message_type'] }}</dd></div>
            <div><dt>Operation</dt><dd>{{ $readiness['operation'] }}</dd></div>
            <div><dt>Action</dt><dd>{{ $readiness['action'] }}</dd></div>
            <div><dt>HTTPS WSDL</dt><dd>{{ $readiness['wsdl_configured'] ? 'Configured' : 'Not configured' }}</dd></div>
            <div><dt>Licence key</dt><dd>{{ $readiness['credentials']['licence_key'] ? 'Configured' : 'Not configured' }}</dd></div>
            <div><dt>MARS reference</dt><dd>{{ $readiness['credentials']['mars_reference'] ? 'Configured' : 'Not configured' }}</dd></div>
            <div><dt>B number</dt><dd>{{ $readiness['credentials']['b_number'] ? 'Configured' : 'Not configured' }}</dd></div>
            <div><dt>Private Car policy type</dt><dd>{{ $readiness['policy_type_verified'] ? 'Verified' : 'Not verified' }}</dd></div>
            <div><dt>Transmission</dt><dd>{{ $readiness['ready'] ? 'Ready for an authorised test' : 'Switched off' }}</dd></div>
        </dl>
        @if ($readiness['blockers'] !== [])
            <h2>Still required</h2>
            <ul class="bullet-list">
                @foreach ($readiness['blockers'] as $blocker)
                    <li>{{ $blocker }}</li>
                @endforeach
            </ul>
        @endif
        <p class="hint">A successful network response is not a successful transfer. The broker reference is stored only when the application response confirms success and returns one reference. Credentials stay in the server environment and are not shown here.</p>
    </section>
    </div>
@endsection
