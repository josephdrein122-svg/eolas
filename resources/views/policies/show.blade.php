@extends('layouts.app')
@php
    $version = $policy->versions->sortByDesc('version_number')->first();
    $renewal = $policy->renewals->sortBy('renewal_date')->first();
    $demonstration = ($version?->snapshot['demonstration'] ?? false) === true || $policy->externalReferences->isEmpty();
@endphp
@section('content')
    <header class="page-header">
        <div>
            <h1>{{ $policy->policy_number }}</h1>
            <p>{{ $policy->customer->display_name }} · {{ $policy->product->name }} · {{ $policy->insurer->name }}</p>
        </div>
        <div class="actions">
            <a class="btn btn-secondary" href="{{ route('customers.show', $policy->customer) }}">Customer</a>
            @can('create', App\Models\Quotation::class)
                <a class="btn btn-primary" href="{{ route('quotations.new', ['customer' => $policy->customer_id, 'product' => $policy->product->code]) }}">New quotation</a>
            @endcan
        </div>
    </header>
    @if ($policy->externalReferences->isNotEmpty())
        <div class="banner">Imported policy {{ $policy->externalReferences->first()->external_id }}. Open GI has not been contacted, and a payment confirmation on its own is not proof of cover.</div>
    @else
        <div class="banner">Demonstration policy. No live insurer, Open GI, payment or cancellation has been triggered. The policy number is an Eòlas record, not an insurer-issued number.</div>
    @endif
    @if ($demonstration)
        <p class="hint">Demonstration record.</p>
    @endif
    @include('sales-coach.panel')
    <section class="card card-pad">
        <dl class="policy-facts">
            <div><dt>Customer</dt><dd><a href="{{ route('customers.show', $policy->customer) }}">{{ $policy->customer->display_name }}</a></dd></div>
            <div><dt>Brand</dt><dd>{{ $policy->customer->brand?->name ?: 'Not recorded' }}</dd></div>
            <div><dt>Product</dt><dd>{{ $policy->product->name }}</dd></div>
            <div><dt>Insurer</dt><dd>{{ $policy->insurer->name }}</dd></div>
            <div><dt>Policy number</dt><dd>{{ $policy->policy_number }}</dd></div>
            <div><dt>Status</dt><dd>{{ $policy->status->label() }}</dd></div>
            <div><dt>Inception date</dt><dd>{{ uk_date($policy->inception_date) }}</dd></div>
            <div><dt>Expiry date</dt><dd>{{ uk_date($policy->expiry_date) }}</dd></div>
            <div><dt>Renewal date</dt><dd>{{ uk_date($renewal?->renewal_date ?? $policy->renewal_date) }}</dd></div>
            <div><dt>Scheme</dt><dd>{{ $policy->scheme?->name ?: 'Not recorded' }}</dd></div>
            <div><dt>Gross premium</dt><dd>{{ money($version?->gross_premium) }}</dd></div>
            <div><dt>IPT</dt><dd>{{ money($version?->ipt) }}</dd></div>
            <div><dt>Fees</dt><dd>{{ money($version?->fees) }}</dd></div>
            <div><dt>Total</dt><dd>{{ money($version?->total) }}</dd></div>
            <div><dt>Linked quotation</dt><dd>@if ($policy->quotation)<a href="{{ route('quotations.show', $policy->quotation) }}">{{ $policy->quotation->reference }}</a>@else Not linked @endif</dd></div>
        </dl>
        @if ($policy->status->value === 'pending')
            <p class="hint">This pending record is stored on the customer file. Cover has not been issued through Eòlas.</p>
        @elseif ($policy->externalReferences->isEmpty())
            <p class="hint">This live record describes an existing policy entered for the customer file.</p>
        @endif
    </section>
    <section class="card" style="margin-top:16px"><div class="card-pad"><h2>Activity</h2></div><div class="table-wrap"><table><tbody>
        @forelse ($activities as $activity)
            <tr><td>{{ $activity->description }}</td><td>{{ uk_datetime($activity->occurred_at) }}</td></tr>
        @empty
            <tr><td class="empty">No activity recorded.</td></tr>
        @endforelse
    </tbody></table></div></section>
    <section class="card" style="margin-top:16px"><div class="card-pad"><h2>Versions</h2></div><div class="table-wrap"><table><tbody>
        @foreach ($policy->versions as $version)
            <tr><td>v{{ $version->version_number }} · {{ $version->transaction_type }}</td><td>{{ money($version->total) }}</td><td>{{ uk_date($version->effective_from) }}</td></tr>
        @endforeach
    </tbody></table></div></section>
    <section class="card" style="margin-top:16px"><div class="card-pad"><h2>Transactions</h2></div><div class="table-wrap"><table><tbody>
        @foreach ($policy->transactions as $transaction)
            <tr><td>{{ $transaction->type }}</td><td>{{ $transaction->description }}</td><td>{{ money($transaction->net_amount) }}</td></tr>
        @endforeach
    </tbody></table></div></section>
@endsection
