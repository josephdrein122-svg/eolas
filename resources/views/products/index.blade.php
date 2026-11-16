@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Products</h1><p>Shared catalogue. A brand only sells the products assigned to it.</p></div></header>
    @foreach ($products as $product)
        <section class="card card-pad">
            <h2>{{ $product->name }}</h2>
            @if (auth()->user()->hasPermission('products.configure') || auth()->user()->hasPermission('manager.command_center.view'))
                <p><a href="{{ route('product-control.show', $product) }}">Open product control</a></p>
            @endif
            <p class="muted">{{ $product->code }} · {{ $product->category }} · {{ $product->description }}</p>
            @foreach ($product->versions as $version)
                <p>Version {{ $version->version }} from {{ uk_date($version->effective_from) }}. Fields: {{ implode(', ', $version->field_schema['fields'] ?? []) }}</p>
            @endforeach
        </section>
    @endforeach
@endsection
