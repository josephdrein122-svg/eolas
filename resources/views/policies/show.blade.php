@extends('layouts.app')
@php
    $version = $policy->versions->sortByDesc('version_number')->first();
    $renewal = $policy->renewals->sortBy('renewal_date')->first();
@endphp
@section('content')
    <header class="page-header">
        <div>
            <h1>{{ $policy->policy_number }} <x-info-tip>The policy number is the record held here. Cover follows the status shown on this page.</x-info-tip></h1>
            <p>{{ $policy->customer->display_name }} · {{ $policy->product->name }} · {{ $policy->insurer?->name ?: ($version?->snapshot['insurer_name'] ?? 'Insurer not recorded') }}</p>
        </div>
        <div class="actions">
            <a class="btn btn-secondary" href="{{ route('customers.show', $policy->customer) }}">Customer</a>
            @can('create', App\Models\Quotation::class)
                <a class="btn btn-primary" href="{{ route('quotations.new', ['customer' => $policy->customer_id, 'product' => $policy->product->code]) }}">New quotation</a>
            @endcan
        </div>
    </header>
    @if ($policy->externalReferences->isNotEmpty())
        <p class="hint">Imported reference {{ $policy->externalReferences->first()->external_id }}.</p>
    @endif
    @include('sales-coach.panel')
    <section class="card card-pad">
        <dl class="policy-facts">
            <div><dt>Customer</dt><dd><a href="{{ route('customers.show', $policy->customer) }}">{{ $policy->customer->display_name }}</a></dd></div>
            <div><dt>Brand</dt><dd>{{ $policy->customer->brand?->name ?: 'Not recorded' }}</dd></div>
            <div><dt>Product</dt><dd>{{ $policy->product->name }}</dd></div>
            <div><dt>Insurer</dt><dd>{{ $policy->insurer?->name ?: ($version?->snapshot['insurer_name'] ?? 'Not recorded') }}</dd></div>
            <div><dt>Policy number</dt><dd>{{ $policy->policy_number }}</dd></div>
            <div><dt>Status</dt><dd>{{ $policy->status->label() }}</dd></div>
            <div><dt>Inception date</dt><dd>{{ uk_date($policy->inception_date) }}</dd></div>
            <div><dt>Expiry date</dt><dd>{{ uk_date($policy->expiry_date) }}</dd></div>
            <div><dt>Renewal date</dt><dd>{{ uk_date($renewal?->renewal_date ?? $policy->renewal_date) }}</dd></div>
            <div><dt>Scheme</dt><dd>{{ $policy->scheme?->name ?: ($version?->snapshot['scheme'] ?? 'Not recorded') }}</dd></div>
            <div><dt>Gross premium</dt><dd>{{ money($version?->gross_premium) }}</dd></div>
            <div><dt>IPT</dt><dd>{{ $policy->simulated && ! ($version?->snapshot['ipt_recorded'] ?? false) ? 'Not recorded' : money($version?->ipt) }}</dd></div>
            <div><dt>Fees</dt><dd>{{ $policy->simulated && ! ($version?->snapshot['fees_recorded'] ?? false) ? 'Not recorded' : money($version?->fees) }}</dd></div>
            <div><dt>Total</dt><dd>{{ money($version?->total) }}</dd></div>
            <div><dt>Linked quotation</dt><dd>@if ($policy->quotation)<a href="{{ route('quotations.show', $policy->quotation) }}">{{ $policy->quotation->reference }}</a>@else Not linked @endif</dd></div>
            @if ($policy->quotation?->operationalBrokerReference())
                <div><dt>Broker reference</dt><dd>{{ $policy->quotation->operationalBrokerReference() }} <button type="button" class="btn" data-copy="{{ $policy->quotation->operationalBrokerReference() }}">Copy</button></dd></div>
            @endif
            @if (filled($policy->quotation?->provider_broker_reference) && $policy->quotation->provider_broker_reference !== $policy->quotation->operationalBrokerReference())
                <div><dt>Open GI prospect</dt><dd>{{ $policy->quotation->provider_broker_reference }}</dd></div>
            @endif
            @if (filled($policy->quotation?->provider_policy_reference))
                <div><dt>Open GI prospect policy</dt><dd>{{ $policy->quotation->provider_policy_reference }}</dd></div>
            @endif
        </dl>
        @if ($policy->status->value === 'pending')
            <p class="hint">Pending. Cover has not been issued.</p>
        @endif
    </section>
    @if (is_array($saleDocuments ?? null))
        @include('documents.partials.desk', [
            'intro' => 'Upload the driving licence and no claim bonus documents for this policy.',
            'action' => route('documents.store'),
            'hidden' => ['customer_id' => $policy->customer_id, 'quotation_id' => $policy->quotation_id],
            'documents' => collect(),
            'requirements' => $saleDocuments['requirements'],
            'due' => 'Chase '.(isset($saleDocuments['task']) ? uk_date($saleDocuments['task']->due_at) : 'in 3 days').' if anything is still missing. Documents are due '.uk_date($saleDocuments['due_on']).'.',
        ])
    @endif
    @include('partials.notes-desk', [
        'notes' => $policyNotes,
        'authors' => $noteAuthors,
        'action' => route('policies.notes.store', $policy),
        'placeholder' => 'Write a note for '.$policy->policy_number.'...',
        'canWrite' => auth()->user()->hasPermission('quotes.create') || auth()->user()->hasPermission('customers.update') || auth()->user()->hasPermission('renewals.manage') || auth()->user()->hasPermission('tasks.manage'),
        'followUp' => true,
    ])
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
