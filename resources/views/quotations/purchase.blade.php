@extends('layouts.app')
@php
    $snapshot = is_array($selection->snapshot) ? $selection->snapshot : [];
    $openGi = filled($snapshot['quote_reference'] ?? null) ? $snapshot['quote_reference'] : null;
    $succeeded = $payment?->status === 'succeeded';
@endphp
@section('content')
    <header class="page-header">
        <div>
            <h1>Payment <x-info-tip>No money is taken on this screen, and cover is not issued here.</x-info-tip></h1>
            <p>{{ $quotation->reference }} · {{ $selection->insurer_name }}</p>
        </div>
        <a class="btn" href="{{ route('quotations.show', $quotation) }}">Back to quotation</a>
    </header>
    <section class="pay-demo">
        <p class="hint">Confirm the amount before continuing. Cover is not issued on this screen.</p>
        @if (session('status'))
            <div class="banner" role="status">{{ session('status') }}</div>
        @endif
        @if ($payment)
            <div @class(['banner', 'pay-demo-result', 'is-success' => $succeeded, 'is-failed' => ! $succeeded]) role="status">
                @if ($succeeded)
                    Payment successful. Transaction {{ $payment->transaction_reference }}.
                    @if ($quotation->purchased_broker_reference)
                        Broker Ref {{ $quotation->purchased_broker_reference }}.
                    @endif
                @elseif ($payment->status === 'declined')
                    Payment declined. Transaction {{ $payment->transaction_reference }}. No purchase was recorded.
                @else
                    Payment cancelled. Transaction {{ $payment->transaction_reference }}. No purchase was recorded.
                @endif
            </div>
        @endif
        <article class="card card-pad pay-demo-card">
            <p class="quote-kicker">Merchant</p>
            <h2>{{ $quotation->brand?->name ?: 'All Sport Insurance' }}</h2>
            <dl class="pay-demo-summary">
                <div><dt>Customer</dt><dd>{{ $quotation->customer?->display_name ?: 'Not recorded' }}</dd></div>
                <div><dt>Insurer</dt><dd>{{ $selection->insurer_name }}</dd></div>
                <div><dt>Quotation</dt><dd>{{ $quotation->reference }}</dd></div>
                <div><dt>Open GI reference</dt><dd>{{ $openGi ?: 'Not returned' }}</dd></div>
                <div><dt>Amount to pay</dt><dd>{{ money((string) $selection->annual_premium) }}</dd></div>
                <div><dt>Payment method</dt><dd>Card</dd></div>
            </dl>
            @if ($succeeded)
                <p>Payment is recorded. The broker reference is held on this quotation.</p>
                @include('quotations.partials.broker-reference')
            @else
                <form method="post" action="{{ route('quotations.purchase.store', $quotation) }}">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                    <fieldset>
                        <legend>Test payment</legend>
                        <label class="pay-choice"><input type="radio" name="outcome" value="success" @checked(old('outcome', 'success') === 'success')> <span><strong>Simulate successful payment</strong><small>Test token PAY-SUCCESS</small></span></label>
                        <label class="pay-choice"><input type="radio" name="outcome" value="declined" @checked(old('outcome') === 'declined')> <span><strong>Simulate declined payment</strong><small>Test token PAY-DECLINED</small></span></label>
                        <label class="pay-choice"><input type="radio" name="outcome" value="cancelled" @checked(old('outcome') === 'cancelled')> <span><strong>Simulate cancelled payment</strong><small>Test token PAY-CANCELLED</small></span></label>
                    </fieldset>
                    @error('outcome')<p class="field-error">{{ $message }}</p>@enderror
                    <p class="hint">No card number, security code or bank account is requested or stored.</p>
                    <button class="btn btn-primary" type="submit">Pay now</button>
                </form>
            @endif
        </article>
    </section>
@endsection
