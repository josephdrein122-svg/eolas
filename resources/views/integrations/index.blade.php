@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Integrations</h1><p>Incoming website events are imported here. No live insurer or Open GI call is made.</p></div><a class="btn" href="{{ route('integrations.hosted-quotes') }}">Hosted eQuotes</a><a class="btn btn-primary" href="{{ route('integrations.events.index') }}">View events</a></header>
    <section class="card"><div class="table-wrap"><table>
        <thead><tr><th>Provider</th><th>Status</th><th></th></tr></thead>
        <tbody>
        @foreach ($providers as $provider)
            @php $connection = $connections->firstWhere('provider', $provider); @endphp
            <tr>
                <td>{{ $provider->label() }}</td>
                <td>{{ $connection?->enabled ? 'Enabled' : 'Disabled' }}</td>
                <td><a href="{{ route('integrations.show', $provider->value) }}">View mock status</a></td>
            </tr>
        @endforeach
        </tbody>
    </table></div></section>
    @if (is_array($readiness))
    <section class="card card-pad" style="margin-top:16px">
        <h2>Ready for an approved test</h2>
        <p>No request is sent from this page. Keys and passwords are not shown.</p>
        <dl class="answer-list">
            @foreach (['getaddress' => 'getAddress.io', 'nvt_vehicle_lookup' => 'NVT vehicle lookup', 'nvt_quote' => 'NVT quotation', 'brooms' => 'Open GI BROOMS'] as $key => $label)
                <div>
                    <dt>{{ $label }}</dt>
                    <dd>{{ $readiness[$key]['blocked_reason'] }}</dd>
                </div>
            @endforeach
        </dl>
        <p>Live call made: {{ $readiness['live_call_made'] ? 'yes' : 'no' }}</p>
    </section>
    @endif
@endsection
