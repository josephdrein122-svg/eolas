@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div><h1>{{ $quotation->reference }}</h1><p>{{ $quotation->customer?->display_name ?? 'Not yet provided' }} · {{ $quotation->product->name }} · {{ $quotation->status->label() }}</p></div>
        @if ($quotation->customer)
        @can('create', App\Models\InsurancePolicy::class)
            <a class="btn btn-primary" href="{{ route('policies.create', ['quotation' => $quotation->id]) }}">Create demonstration policy</a>
        @endcan
        @endif
    </header>
    @if (session('status'))
        <div class="banner" role="status">{{ session('status') }}</div>
    @endif
    @include('quotations.partials.instructions')
    @include('sales-coach.panel')
    <nav class="tabs" aria-label="Quotation sections">
        @foreach (['quotation' => 'Quotation', 'answers' => 'Answers', 'payment' => 'Payment'] as $key => $label)
            <a href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => $key]) }}" @class(['active' => $section === $key])>{{ $label }}</a>
        @endforeach
    </nav>
    @if ($section === 'answers')
        @include('quotations.partials.answers')
    @elseif ($section === 'payment')
        @include('quotations.partials.payment')
    @else
        @if ($quotation->source === 'quote_buy' && ($quotation->latestVersion?->proposal_data['demonstration'] ?? true))
            <div class="banner">Demonstration rate produced in Quote & Buy. This is not an insurer quotation. No payment has been taken and no cover has been issued.</div>
        @elseif ($quotation->source === 'quote_buy')
            <div class="banner">{{ $quotation->latestVersion?->proposal_data['rate_label'] ?? 'Quotation results are stored.' }} No payment has been taken and no cover has been issued.</div>
        @elseif (in_array($quotation->source, ['gap_website', 'wedding_website'], true))
            <div class="banner">Imported from {{ $quotation->source_website ?: 'the quotation website' }}. Purchase: {{ $quotation->purchase_status?->label() ?? '—' }}. Payment: {{ $quotation->payment_status?->label() ?? '—' }}. A confirmed payment is not insurance cover.</div>
        @else
            <div class="banner">This quotation was entered in Eòlas. No live insurer or Open GI transaction has been sent.</div>
        @endif
        @foreach ($quotation->versions as $version)
            <section class="card card-pad quote-record">
                <h2>Version {{ $version->version_number }}</h2>
                <p>{{ $version->proposal_data['risk_summary'] ?? 'No risk summary.' }}</p>
                <dl class="quote-figures">
                    <div><dt>Total</dt><dd>{{ money($version->total) }}</dd></div>
                    <div><dt>Gross</dt><dd>{{ money($version->gross_premium) }}</dd></div>
                    <div><dt>Net</dt><dd>{{ money($version->net_premium) }}</dd></div>
                    <div><dt>IPT</dt><dd>{{ money($version->ipt) }}</dd></div>
                    <div><dt>Commission</dt><dd>{{ money($version->commission) }}</dd></div>
                    <div><dt>Broker fee</dt><dd>{{ money($version->broker_fee) }}</dd></div>
                    <div><dt>Fees</dt><dd>{{ money($version->fees) }}</dd></div>
                </dl>
                @if ($version->options->isNotEmpty())
                    <h3>Insurer options</h3>
                    <ul class="result-list">
                        @foreach ($version->options as $option)
                            <li>
                                <div class="result-line">
                                    <span>{{ $option->insurer->name }}@if($option->scheme) · {{ $option->scheme->name }}@endif</span>
                                    <strong>{{ money($option->total) }}</strong>
                                </div>
                                @if (! empty($option->response_data['note']))
                                    <p class="result-reason">{{ $option->response_data['note'] }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @else
                    <h3>Quote results</h3>
                    @include('quotations.partials.result-list', ['results' => $version->proposal_data['insurer_results'] ?? [], 'addons' => $version->proposal_data['panel_addons'] ?? []])
                @endif
                <div class="proposal-sheet">
                    @include('partials.proposal', ['data' => $version->proposal_data])
                </div>
            </section>
        @endforeach
    @endif
@endsection
