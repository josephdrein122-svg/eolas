@extends('layouts.app')
@section('content')
    <div class="insight-desk">
    <header class="page-header">
        <div>
            <h1>Revenue Intelligence</h1>
            <p>{{ $report['period'] }}. {{ $report['methodology'] }}</p>
        </div>
        <a class="btn" href="{{ route('intelligence.revenue.export', request()->query()) }}">Export filtered quotations</a>
    </header>
    @if (session('status'))<p class="quote-save" role="status">{{ session('status') }}</p>@endif
    @if ($report['sample_warning'])<p class="chip">{{ $report['sample_warning'] }}</p>@endif
    <form class="insight-filters" method="get" action="{{ route('intelligence.revenue') }}">
        <label>From<input type="date" name="from" value="{{ $report['filters']['from'] }}"></label>
        <label>To<input type="date" name="to" value="{{ $report['filters']['to'] }}"></label>
        <label>Product<select name="product"><option value="">All</option>@foreach ($products as $product)<option value="{{ $product->id }}" @selected($report['filters']['product'] === $product->id)>{{ $product->name }}</option>@endforeach</select></label>
        <label>Insurer<input name="insurer" value="{{ $report['filters']['insurer'] }}"></label>
        <label>Scheme<input name="scheme" value="{{ $report['filters']['scheme'] }}"></label>
        <label>Agent<select name="agent"><option value="">All</option>@foreach ($agents as $agent)<option value="{{ $agent->id }}" @selected($report['filters']['agent'] === $agent->id)>{{ $agent->name }}</option>@endforeach</select></label>
        <label>Team<select name="team"><option value="">All</option>@foreach ($teams as $team)<option value="{{ $team->id }}" @selected($report['filters']['team'] === $team->id)>{{ $team->name }}</option>@endforeach</select></label>
        <label>Status<select name="status"><option value="">All</option>@foreach ($statuses as $status)<option value="{{ $status->value }}" @selected($report['filters']['status'] === $status->value)>{{ $status->label() }}</option>@endforeach</select></label>
        <button class="btn btn-primary" type="submit">Apply filters</button>
    </form>
    <section class="intel-kpis" aria-label="Revenue figures">
        @foreach ([
            'Quotations created' => [$report['created'], 'Stored quotations in this filter'],
            'Quotations sold' => [$report['sold'], 'Converted, checkout completed, or linked to a policy'],
            'Conversion' => [$report['conversion_rate'] === null ? '—' : $report['conversion_rate'].'%', $report['sold'].' sold of '.$report['conversion_denominator'].' with an outcome'],
            'Outstanding unsold' => [$report['outstanding'], 'Open quotations, not counted as lost'],
            'Lost' => [$report['lost'], 'Declined, or a stored lost reason'],
            'Recoverable' => [$report['recoverable'], 'Open Quote Recovery opportunities'],
        ] as $label => [$value, $note])
            <article class="card"><p>{{ $label }}</p><strong>{{ $value }}</strong><span>{{ $note }}</span></article>
        @endforeach
        @if ($commercial)
            <article class="card"><p>Written premium</p><strong>{{ \App\Support\Money::format($report['written_premium']['amount']) }}</strong><span>{{ $report['written_premium']['count'] }} recorded, {{ $report['written_premium']['missing'] }} missing</span></article>
            <article class="card"><p>Average customer premium</p><strong>{{ \App\Support\Money::format($report['average_customer_premium']) }}</strong><span>{{ $report['customer_premium_count'] }} recorded customer prices</span></article>
            <article class="card"><p>Broker fees recorded</p><strong>{{ \App\Support\Money::format($report['broker_fees']) }}</strong><span>{{ $report['broker_fee_count'] }} selection records</span></article>
            <article class="card"><p>Commission verified</p><strong>{{ $report['commission'] === null ? 'Not recorded' : \App\Support\Money::format($report['commission']) }}</strong><span>{{ $report['commission_count'] }} policy transactions</span></article>
            <article class="card"><p>Estimated brokerage revenue</p><strong>{{ $report['estimated_revenue'] === null ? 'Not estimated' : \App\Support\Money::format($report['estimated_revenue']) }}</strong><span>Estimate. Not written premium.</span></article>
            <article class="card"><p>Average revenue per sale</p><strong>{{ \App\Support\Money::format($report['average_revenue_per_sale']) }}</strong><span>Estimate where a revenue figure exists</span></article>
            <article class="card"><p>Discounts applied</p><strong>{{ $report['discounts'] === null ? 'Not recorded' : \App\Support\Money::format($report['discounts']) }}</strong><span>{{ $report['discount_count'] }} recorded</span></article>
            <article class="card"><p>Intentional losses</p><strong>{{ $report['intentional_losses'] === null ? 'Not recorded' : \App\Support\Money::format($report['intentional_losses']) }}</strong><span>{{ $report['loss_count'] }} negative adjustments</span></article>
        @else
            <article class="card"><p>Commercial amounts</p><strong>Hidden</strong><span>This role cannot view commission, fees or margins.</span></article>
        @endif
    </section>
    <div class="insight-splits">
    @foreach (['by_agent' => 'Sales by agent', 'by_team' => 'Sales by team', 'by_brand' => 'This brokerage', 'by_product' => 'By product', 'by_insurer' => 'By insurer', 'by_scheme' => 'By scheme'] as $key => $heading)
        <section class="insight-panel">
            <h2>{{ $heading }}</h2>
            @if (in_array($key, ['by_insurer', 'by_scheme'], true))
                <p>Current insurer selections. Created is the number of selections. Sold is how many of those quotations have been sold. Written premium uses sold selections only.</p>
            @endif
            @if ($report[$key] === [])
                <p class="insight-empty">No stored records for this split.</p>
            @else
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Name</th><th>Created</th><th>Sold</th>@if ($commercial && isset($report[$key][0]['written_premium']))<th>Written premium</th>@endif</tr></thead>
                        <tbody>
                            @foreach ($report[$key] as $row)
                                <tr>
                                    <td>{{ $row['name'] }}</td>
                                    <td>{{ $row['created'] ?? '—' }}</td>
                                    <td>{{ $row['sold'] }}</td>
                                    @if ($commercial && array_key_exists('written_premium', $row))<td>{{ \App\Support\Money::format($row['written_premium']) }}</td>@endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endforeach
    </div>
    <section class="insight-panel">
        <h2>Premium and conversion trend</h2>
        <p>Each month uses quotations created in that month. Conversion is sold divided by created, and is blank when nothing was created.</p>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Month</th><th>Created</th><th>Sold</th><th>Conversion</th></tr></thead>
                <tbody>
                    @forelse ($report['trends'] as $month)
                        <tr><td>{{ $month['month'] }}</td><td>{{ $month['created'] }}</td><td>{{ $month['sold'] }}</td><td>{{ $month['conversion_rate'] === null ? '—' : $month['conversion_rate'].'%' }}</td></tr>
                    @empty
                        <tr><td colspan="4">No months in this filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
    <section class="insight-panel">
        <h2>Opportunities</h2>
        @forelse ($insights as $insight)
            <article class="insight-opportunity">
                <h3>{{ $insight['title'] }}</h3>
                @if ($insight['state'] !== 'open')<p class="chip">{{ ucfirst($insight['state']) }}</p>@endif
                <p>{{ $insight['body'] }}</p>
                <p class="insight-meta">{{ $report['period'] }}. {{ $insight['records'] }} records. {{ $insight['methodology'] }}</p>
                <p class="insight-meta">{{ $insight['limitations'] }} @if ($insight['confidence']) {{ $insight['confidence'] }} @endif</p>
                <p class="insight-links">
                    @foreach ($insight['quotation_ids'] as $id)
                        <a href="{{ route('quotations.show', $id) }}">Open quotation</a>
                    @endforeach
                </p>
                @if ($canAct && $insight['state'] === 'open')
                    <form method="post" action="{{ route('intelligence.revenue.task') }}">
                        @csrf
                        @foreach ($report['filters'] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                        <input type="hidden" name="fingerprint" value="{{ $insight['fingerprint'] }}">
                        <label>Assign tasks to
                            <select name="assigned_user_id"><option value="">Me</option>@foreach ($agents as $agent)<option value="{{ $agent->id }}">{{ $agent->name }}</option>@endforeach</select>
                        </label>
                        <button class="btn" type="submit">Create follow-up tasks</button>
                    </form>
                @endif
                @if ($insight['kind'] === 'pricing_opportunity' && $canPrice)
                    <a class="btn" href="{{ route('pricing.index') }}">Open Pricing Studio</a>
                @endif
                @if ($insight['state'] === 'open')
                    <form method="post" action="{{ route('intelligence.revenue.state') }}">
                        @csrf
                        @foreach ($report['filters'] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                        <input type="hidden" name="fingerprint" value="{{ $insight['fingerprint'] }}">
                        <input type="hidden" name="kind" value="{{ $insight['kind'] }}">
                        <button class="btn" name="insight_status" value="acknowledged" type="submit">Acknowledge</button>
                        <button class="btn" name="insight_status" value="dismissed" type="submit">Dismiss</button>
                    </form>
                @endif
            </article>
        @empty
            <p class="insight-empty">No opportunity met the sample and evidence rules for this filter.</p>
        @endforelse
    </section>
    <section class="insight-panel">
        <h2>Quotations in this filter</h2>
        @forelse ($report['rows'] as $row)
            <p class="insight-quote"><a href="{{ route('quotations.show', $row['id']) }}">{{ $row['reference'] }}</a> <span>{{ $row['status'] }}</span> <span>{{ $row['created'] }}</span></p>
        @empty
            <p class="insight-empty">No quotations match these filters.</p>
        @endforelse
    </section>
    </div>
@endsection
