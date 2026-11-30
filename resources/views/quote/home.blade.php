@extends('layouts.quote')
@section('content')
    <p class="ask-saved" data-device-notice hidden></p>
    <header class="page-header">
        <div>
            <p class="journey-kicker">{{ $brandName ?? 'Riviera Insurance' }}</p>
            <h1>What would you like to cover? <x-info-tip>Choose a product to begin. No payment is taken on this page and no cover is issued.</x-info-tip></h1>
            <p>Choose Private Car or Taxi. No payment is taken on this page and no cover is issued.</p>
        </div>
    </header>
    <div class="product-grid @if (count($products) === 2) is-pair @endif">
        @foreach ($products as $code => $product)
            <article class="card card-pad product-card">
                <x-icon :name="$product['icon']" />
                <h2>{{ $product['name'] }}</h2>
                <p>{{ $product['description'] }}</p>
                @if (! empty($product['external_url']))
                    <p>Online quotation on the existing Riviera site.</p>
                    <a class="btn btn-primary" href="{{ $product['external_url'] }}">Get a quote</a>
                @elseif (! empty($product['public_journey']))
                    <p>Enter your vehicle and driver details. We'll save the enquiry for an agent to continue. A live price is not shown.</p>
                    <a class="btn btn-primary" href="{{ route($product['public_journey']) }}">Start car quote</a>
                @elseif ($product['enabled'])
                    <p>Online quotation. Insurer rating stays off until it is authorised.</p>
                    <a class="btn btn-primary" href="{{ route('quote.product', $code) }}">{{ $code === 'taxi' ? 'Start taxi quote' : 'Get a quote' }}</a>
                @elseif ($code === 'home')
                    <p>Offered by this broker. Online rating is not connected, so a live price is not shown. You can save the property details and an agent can continue them.</p>
                    <a class="btn btn-primary" href="{{ route('quote.product', $code) }}">Continue without a price</a>
                @else
                    <p>Reserved. Online quotation is not available.</p>
                    <span class="badge">Not available yet</span>
                @endif
            </article>
        @endforeach
    </div>
@endsection
