@extends('layouts.quote')
@section('content')
    <section class="card card-pad">
        <h1>This quotation has expired</h1>
        <p>The saved quotation can no longer be opened. Start again from the product list.</p>
        <a class="btn btn-primary" href="{{ route('quote.home') }}">Quote & Buy</a>
    </section>
@endsection
