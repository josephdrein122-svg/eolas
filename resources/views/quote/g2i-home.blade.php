@extends('layouts.quote')
@section('content')
    <header class="page-header">
        <div>
            <p class="journey-kicker">Got 2 Insure</p>
            <h1>Private car insurance</h1>
            <p>This quotation is prepared for Got 2 Insure. It uses the shared Private Car questions. Insurer rating is not connected, so a price is not shown and cover is not issued. Official contact details have not been supplied.</p>
        </div>
    </header>
    <article class="card card-pad product-card">
        <h2>Private Car</h2>
        <p>Answer online. If the risk needs an agent, the quotation is kept and can be corrected without losing the original answers.</p>
        <a class="btn btn-primary" href="{{ route('quote.g2i.private-car') }}">Get a car insurance quote</a>
    </article>
@endsection
