@extends('layouts.app')

@section('content')
    <section class="ionad-panel" aria-labelledby="ionad-connect-title">
        <div class="ionad-panel-head">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M7 7h10v10H7z"/><path d="M4 10V4h6M20 14v6h-6"/></svg>
            <h2 id="ionad-connect-title">Connect to Eòlas</h2>
            <p @class(['ionad-status', 'is-wait' => $ionad['connection'] !== 'Connected'])>
                <i></i>
                <span>{{ $ionad['connection'] }}@if ($ionad['expires_at']) until {{ $ionad['expires_at'] }}@endif</span>
            </p>
        </div>
        <p class="ionad-help">This allows Ionad Car Autofill to read Private Car quotations for {{ $currentBrand->name ?? 'this broker' }} for two hours. It does not submit a quotation or change Ionad.</p>
        <form method="post" action="{{ route('ionad.token') }}">
            @csrf
            <button class="btn ionad-copy" type="submit">Approve this broker</button>
        </form>
        @if (session('ionad_grant'))
            <p class="ionad-help">Approved. Keep this page open and reopen Ionad Car Autofill. You do not need to copy a token.</p>
        @endif
    </section>
@endsection
