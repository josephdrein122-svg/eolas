@extends('layouts.app')
@section('content')
    <div class="integration-desk">
        <header class="page-header">
            <div>
                <h1>Integrations <x-info-tip>Connections used by this brand. Opening this page does not contact an insurer.</x-info-tip></h1>
                <p>Connections for {{ $currentBrand->name }}.</p>
            </div>
            <div class="header-actions">
                <a class="btn" href="{{ route('integrations.hosted-quotes') }}">Hosted eQuotes</a>
                <a class="btn" href="{{ route('integrations.open-gi') }}">Open GI transfer</a>
                <a class="btn" href="{{ route('integrations.microsoft') }}">Microsoft 365</a>
                @if (auth()->user()->hasPermission('integrations.manage'))
                    <a class="btn" href="{{ route('open-gi-test.create') }}">Historical lookup</a>
                @endif
                <a class="btn btn-primary" href="{{ route('integrations.events.index') }}">View events</a>
            </div>
        </header>

        <div class="stack">
            <section class="card" aria-label="Integration providers">
                <div class="card-head">
                    <div>
                        <h2>Providers</h2>
                        <p>No request is sent from this page. Keys and passwords are not shown.</p>
                    </div>
                    <span class="product-chip"><span class="work-dot is-slate"></span>{{ count($providers) }} {{ count($providers) === 1 ? 'provider' : 'providers' }}</span>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Provider</th>
                                <th>Status</th>
                                <th>Mock status</th>
                            </tr>
                        </thead>
                        <tbody>
                        @foreach ($providers as $provider)
                            @php $connection = $connections->firstWhere('provider', $provider); @endphp
                            <tr>
                                <td><strong>{{ $provider->label() }}</strong></td>
                                <td>
                                    @if ($connection?->enabled)
                                        <span class="product-chip"><span class="work-dot is-green"></span>Enabled</span>
                                    @else
                                        <span class="product-chip"><span class="work-dot is-slate"></span>Disabled</span>
                                    @endif
                                </td>
                                <td><a class="btn" href="{{ route('integrations.show', $provider->value) }}">View mock status</a></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            @if (is_array($readiness))
                <section class="card" aria-label="Ready for an approved test">
                    <div class="card-head">
                        <div>
                            <h2>Ready for an approved test</h2>
                            <p>No request is sent from this page. Keys and passwords are not shown.</p>
                        </div>
                        <span class="product-chip"><span class="work-dot is-slate"></span>Live call made: {{ $readiness['live_call_made'] ? 'yes' : 'no' }}</span>
                    </div>
                    <div class="readiness-grid">
                        @foreach ([
                            'getaddress' => ['getAddress.io', 'Keys and passwords are not shown.'],
                            'nvt_vehicle_lookup' => ['NVT vehicle lookup', 'Keys and passwords are not shown.'],
                            'nvt_quote' => ['NVT quotation', 'No request is sent from this page.'],
                            'brooms' => ['Open GI BROOMS', 'Review mode only while switched off.'],
                        ] as $key => [$label, $note])
                            <article class="readiness-item">
                                <div class="readiness-top">
                                    <h3>{{ $label }}</h3>
                                    <span class="product-chip"><span class="work-dot {{ ($readiness[$key]['ready_for_approved_test'] ?? false) ? 'is-green' : 'is-slate' }}"></span>{{ ($readiness[$key]['ready_for_approved_test'] ?? false) ? 'Ready' : 'Disabled' }}</span>
                                </div>
                                <p>{{ $readiness[$key]['blocked_reason'] }}</p>
                                <div class="readiness-foot">
                                    <span>{{ $note }}</span>
                                    <span class="product-chip"><span class="work-dot is-slate"></span>Live call made: {{ $readiness['live_call_made'] ? 'yes' : 'no' }}</span>
                                </div>
                            </article>
                        @endforeach
                    </div>
                </section>
            @endif
        </div>
    </div>
@endsection
