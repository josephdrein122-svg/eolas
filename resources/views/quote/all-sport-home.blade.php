@extends('layouts.quote')
@section('content')
    <header class="page-header">
        <div>
            <p class="journey-kicker">All Sport Insurance</p>
            <h1>Private car insurance <x-info-tip>A live insurer price is not shown, and cover is not issued online.</x-info-tip></h1>
            <p>Private Car uses the same questions for every broker.</p>
        </div>
    </header>
    <article class="card card-pad product-card">
        <h2>Private Car</h2>
        <p>Answer the vehicle, driver and cover questions online. No premium is shown, and cover is not issued.</p>
        <a class="btn btn-primary" href="{{ route('quote.all-sport.private-car') }}">Start a Private Car quotation</a>
    </article>
@endsection
