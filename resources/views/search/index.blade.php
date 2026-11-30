@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Search <x-info-tip>Search customers, quotations, policies and claims.</x-info-tip></h1><p>@if($term !== '') Results for “{{ $term }}” @else Enter a search above. @endif</p></div></header>
    <section class="card card-pad"><h2>Customers</h2>@forelse ($customers as $customer)<p><a href="{{ route('customers.show', $customer) }}">{{ $customer->display_name }}</a> · {{ $customer->reference }}</p>@empty<p class="muted">No customers.</p>@endforelse</section>
    <section class="card card-pad"><h2>Quotations</h2>@forelse ($quotations as $quotation)<p><a href="{{ route('quotations.show', $quotation) }}">{{ $quotation->reference }}</a> · {{ $quotation->customer?->display_name ?? 'Not yet provided' }}</p>@empty<p class="muted">No quotations.</p>@endforelse</section>
    <section class="card card-pad"><h2>Policies</h2>@forelse ($policies as $policy)<p><a href="{{ route('policies.show', $policy) }}">{{ $policy->policy_number }}</a> · {{ $policy->customer->display_name }}</p>@empty<p class="muted">No policies.</p>@endforelse</section>
@endsection
