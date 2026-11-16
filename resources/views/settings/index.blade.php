@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Settings</h1><p>Environment {{ config('app.env') }}. Secrets stay in the environment file, not in source.</p></div></header>
    <section class="card card-pad">
        <p>Platform name: {{ config('eolas.name') }}</p>
        <p>Primary colour: {{ config('eolas.branding.primary') }}</p>
        <p>Display timezone: {{ config('eolas.display_timezone') }}</p>
        <p>Renewal horizon: {{ config('eolas.renewal_horizon_days') }} days</p>
        <p>Duplicate warning threshold: {{ config('eolas.duplicate_threshold') }}</p>
        <p>Queue connection: {{ config('queue.default') }}</p>
        <p>Integrations environment: {{ config('integrations.environment') }}</p>
        <p><a href="{{ route('settings.ai') }}">AI configuration</a></p>
    </section>
    <section class="card card-pad">
        <h2>Quotation references</h2>
        <p>New quotations for this broker use {{ $quotationPrefix }}. Customer, policy and claim numbers are unchanged. Existing quotation references are not rewritten.</p>
        @if ($canManagePrefix)
            <form method="post" action="{{ route('settings.quotation-prefix') }}">
                @csrf
                @method('PUT')
                <div class="field">
                    <label for="prefix">Prefix for future quotations</label>
                    <input id="prefix" name="prefix" value="{{ old('prefix', $quotationPrefix) }}" required maxlength="6" pattern="[A-Za-z0-9]{2,6}">
                </div>
                <button class="btn btn-primary" type="submit">Save prefix</button>
            </form>
        @endif
    </section>
    @if ($canManageTerms)
        <section class="card card-pad">
            <h2>Payment terms</h2>
            <p>Deposit, instalment fee, extra payments, and the scripts agents read. These are demonstration scripts until the firm replaces them.</p>
            @include('quotations.partials.terms-form', ['action' => route('settings.payment-terms')])
        </section>
    @endif
@endsection
