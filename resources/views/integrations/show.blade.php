@extends('layouts.app')
@section('content')
    <div class="integration-desk">
        <p class="crumb"><a href="{{ route('integrations.index') }}">Integrations</a> › {{ $currentBrand?->name ?? 'This broker' }} › {{ strtoupper($result['provider']) }}</p>
        <header class="page-header">
            <div>
                <h1>{{ strtoupper($result['provider']) }}</h1>
                <p>{{ $result['message'] }}</p>
            </div>
            <div class="header-actions">
                <a class="btn" href="{{ route('integrations.index') }}">Integrations</a>
            </div>
        </header>
        <section class="card">
            <div class="card-head">
                <h2>Mock status</h2>
                <span class="product-chip"><span class="work-dot is-slate"></span>Live call made: {{ $result['live_call_made'] ? 'yes' : 'no' }}</span>
            </div>
            <dl class="answer-list is-two">
                <div><dt>Connected</dt><dd>{{ $result['connected'] ? 'yes' : 'no' }}</dd></div>
                <div><dt>Live call made</dt><dd>{{ $result['live_call_made'] ? 'yes' : 'no' }}</dd></div>
            </dl>
            <pre>{{ json_encode($result['mock'], JSON_PRETTY_PRINT) }}</pre>
        </section>
    </div>
@endsection
