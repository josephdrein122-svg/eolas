@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>Purchase preparation</h1>
            <p>{{ $quotation->reference }} · {{ $selection->insurer_name }}</p>
        </div>
    </header>
    <section class="card card-pad">
        <p class="quote-kicker">Not available</p>
        <h2>{{ $selection->insurer_name }}</h2>
        <p class="insurer-premium">{{ money((string) $selection->annual_premium) }} annual premium</p>
        <p>Purchasing this quotation is not available. The stored selection does not bind cover, take payment, start the policy, or issue documents.</p>
        <p>Open GI has not been asked to accept this quotation.</p>
        <a class="btn" href="{{ route('quotations.show', $quotation) }}">Return to the quotation</a>
    </section>
@endsection
