@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>Product Control Centre</h1>
            <p>Each product keeps its own insurers, schemes and commercial records. External rating systems are not changed here.</p>
        </div>
    </header>
    @foreach ($products as $product)
        <section class="card card-pad">
            <h2><a href="{{ route('product-control.show', $product) }}">{{ $product->name }}</a></h2>
            <p class="muted">{{ $product->code }} · {{ $product->schemes_count }} stored {{ \Illuminate\Support\Str::plural('scheme', $product->schemes_count) }}</p>
        </section>
    @endforeach
@endsection
