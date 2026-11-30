@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Products <x-info-tip>A brand sells the products assigned to it.</x-info-tip></h1><p>Products available to {{ $currentBrand->name }}.</p></div></header>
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
