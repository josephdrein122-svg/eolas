@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>Needs an agent <x-info-tip>These quotations are waiting for an adviser. A stored total is not a premium.</x-info-tip></h1>
            <p>Got 2 Insure online Private Car quotations. Nothing in this queue has been sent to an insurer, and a stored total is not a premium.</p>
        </div>
    </header>
    @if (session('continuation_url'))
        <div class="banner" role="status">The customer continuation link is shown once. The previous link no longer opens the quotation. <a href="{{ session('continuation_url') }}">Open the customer's quotation</a></div>
    @endif
    <section class="ops-metrics">
        <article class="card ops-stat"><span>Referred</span><strong>{{ $counts['referred'] }}</strong></article>
        <article class="card ops-stat"><span>Incomplete</span><strong>{{ $counts['incomplete'] }}</strong></article>
        <article class="card ops-stat"><span>Waiting for rating</span><strong>{{ $counts['awaiting'] }}</strong></article>
        <article class="card ops-stat"><span>Abandoned</span><strong>{{ $counts['abandoned'] }}</strong></article>
    </section>
    @foreach (['referred' => 'Referred', 'incomplete' => 'Incomplete', 'awaiting' => 'Waiting for rating', 'abandoned' => 'Abandoned'] as $key => $label)
        <section class="card">
            <div class="card-pad ops-card-head"><h2>{{ $label }}</h2></div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Reference</th><th>Customer</th><th>Step</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    @forelse ($groups[$key] as $quotation)
                        <tr>
                            <td><a href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => 'requote']) }}">{{ $quotation->reference }}</a></td>
                            <td>{{ $quotation->customer?->display_name ?? 'Customer not recorded' }}</td>
                            <td>{{ $quotation->current_step ?: 'Not started' }}</td>
                            <td>{{ $quotation->status->label() }}</td>
                            <td>
                                @if (auth()->user()->hasPermission('quotes.create') && in_array($quotation->status->value, ['draft', 'referred', 'expired'], true))
                                    <form method="post" action="{{ route('quotations.continuation', $quotation) }}">
                                        @csrf
                                        <button class="btn" type="submit">Continuation link</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td class="empty" colspan="5">None in this group.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach
@endsection
