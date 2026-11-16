@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Commercial insurance</h1><p>Commercial risks use the shared risk records and product-specific proposal data.</p></div></header>
    <section class="card card-pad">
        <p>{{ $product?->description ?? 'The commercial product is not assigned to this brand.' }}</p>
        @forelse ($risks as $risk)
            <p>{{ $risk->label }} · {{ $risk->customer->display_name }} · {{ $risk->type }}</p>
        @empty
            <p class="muted">No insured risks for this brand yet.</p>
        @endforelse
    </section>
@endsection
