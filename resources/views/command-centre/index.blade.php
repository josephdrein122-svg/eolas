@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>Manager Command Centre</h1>
            <p>Counts below are records stored in Eòlas for the selected brand. A quotation is not a written policy. Intelligence can read this configuration and cannot publish a change.</p>
        </div>
    </header>
    <div class="manage-stack">
    <form class="card card-pad" method="get" action="{{ route('command-centre.index') }}">
        <div class="form-grid">
            <div class="field">
                <label for="period">Period</label>
                <select id="period" name="period">
                    @foreach ($periods as $value => $label)
                        <option value="{{ $value }}" @selected($report['period'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="product">Product</label>
                <select id="product" name="product">
                    <option value="">All products</option>
                    @foreach ($report['products'] as $product)
                        <option value="{{ $product->id }}" @selected($report['product_id'] === $product->id)>{{ $product->name }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <button class="btn btn-primary" type="submit">Apply</button>
    </form>
    <section class="ops-metrics">
        <article class="card ops-stat"><span>Quotations</span><strong>{{ number_format($report['quotes']['total']) }}</strong><em>{{ number_format($report['previous_quotes']['total']) }} in the previous window</em></article>
        <article class="card ops-stat"><span>Quoted</span><strong>{{ number_format($report['quotes']['quoted']) }}</strong><em>Status quoted. Not a policy.</em></article>
        <article class="card ops-stat"><span>Referred</span><strong>{{ number_format($report['quotes']['referred']) }}</strong><em>{{ number_format($report['quotes']['declined']) }} declined</em></article>
        <article class="card ops-stat"><span>Policies incepted</span><strong>{{ number_format($report['policies']) }}</strong><em>{{ number_format($report['previous_policies']) }} in the previous window</em></article>
    </section>
    @if ($report['finance'])
        <section class="card card-pad">
            <h2>Stored transaction totals</h2>
            <p>{{ $report['finance']['coverage'] }}</p>
            <p>Gross premium {{ money($report['finance']['gross_premium']) }}. Commission {{ money($report['finance']['commission']) }}.</p>
        </section>
    @else
        <section class="card card-pad"><p class="muted">Finance totals stay hidden without finance permission.</p></section>
    @endif
    <section class="card">
        <div class="table-wrap"><table>
            <thead><tr><th>Product</th><th>Quotations</th><th>Policies incepted</th></tr></thead>
            <tbody>
            @forelse ($report['by_product'] as $row)
                <tr><td>{{ $row['name'] }}</td><td>{{ $row['quotes'] }}</td><td>{{ $row['policies'] }}</td></tr>
            @empty
                <tr><td colspan="3">No quotations or policies were stored in this period.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
    <div class="ops-grid">
        <section class="card card-pad">
            <h2>Needs my approval</h2>
            @forelse ($report['approvals'] as $agreement)
                <p><a href="{{ route('product-control.show', ['product' => $agreement->product_id, 'tab' => 'terms']) }}">{{ $agreement->name }}</a> · {{ $agreement->insurer?->name }} · {{ $agreement->product?->name }}</p>
            @empty
                <p class="muted">No agreements are waiting for approval.</p>
            @endforelse
        </section>
        <section class="card card-pad">
            <h2>Expiring agreements</h2>
            @forelse ($report['expiring'] as $agreement)
                <p>{{ $agreement->name }} ends {{ uk_date($agreement->effective_until) }}. {{ $agreement->scheme?->name ?? 'Whole product' }}.</p>
            @empty
                <p class="muted">No published agreement ends in the next 30 days.</p>
            @endforelse
        </section>
        <section class="card card-pad">
            <h2>Insurer notices</h2>
            @forelse ($report['notices'] as $instruction)
                <p><a href="{{ route('product-control.show', ['product' => $instruction->product_id, 'tab' => 'terms']) }}">{{ $instruction->title }}</a></p>
            @empty
                <p class="muted">No pinned insurer instruction is active.</p>
            @endforelse
        </section>
        <section class="card card-pad">
            <h2>Renewals due</h2>
            @forelse ($report['renewals'] as $renewal)
                <p>{{ $renewal->policy?->policy_number ?? 'Policy' }} · {{ uk_date($renewal->renewal_date) }}</p>
            @empty
                <p class="muted">No renewal is due inside the configured horizon.</p>
            @endforelse
        </section>
        <section class="card card-pad">
            <h2>Eòlas Intelligence</h2>
            <p class="muted">Intelligence can read the published configuration. It cannot publish a change or alter an insurer premium.</p>
            <p>{{ $insights['published'] }} published rules and {{ $insights['agreements'] }} published agreements are stored. {{ $insights['quotations'] }} quotations are stored for this selection.</p>
            @forelse ($insights['expiring'] as $rule)
                <p>{{ $rule->name }} ends {{ uk_date($rule->effective_until) }}.</p>
            @empty
                <p class="muted">No published discount ends in the next 30 days.</p>
            @endforelse
            @forelse ($insights['conflicts'] as $conflict)
                <p>{{ $conflict }}</p>
            @empty
                <p class="muted">No overlapping published rules were found.</p>
            @endforelse
        </section>
    </div>
    <section class="card">
        <div class="card-pad"><h2>Overdue underwriter submissions</h2><p class="muted">Submissions still awaiting a reply after the follow-up date. This is a work list, not a prediction.</p></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Quotation</th><th>Underwriter</th><th>Sent</th><th>Days waiting</th><th>Agent</th><th>Follow-up</th><th>Status</th></tr></thead>
            <tbody>
                @forelse ($overdueSubmissions as $submission)
                    <tr>
                        <td>@if ($submission->quotation)<a href="{{ route('quotations.show', ['quotation' => $submission->quotation, 'section' => 'submissions']) }}">{{ $submission->quotation->reference }}</a>@endif<div class="muted">{{ $submission->quotation?->customer?->display_name }}</div></td>
                        <td>{{ $submission->organisation?->name }}</td>
                        <td>{{ $submission->submitted_on ? uk_date($submission->submitted_on) : 'Not recorded' }}</td>
                        <td>{{ $submission->daysWaiting() ?? '—' }}</td>
                        <td>{{ $submission->assignee?->name ?? 'Unassigned' }}</td>
                        <td>{{ $submission->follow_up_on ? uk_date($submission->follow_up_on) : 'Not set' }}</td>
                        <td><span class="badge {{ $submission->status->badge() }}">{{ $submission->status->label() }}</span></td>
                    </tr>
                @empty
                    <tr><td class="empty" colspan="7">No underwriter submission is overdue.</td></tr>
                @endforelse
            </tbody>
        </table></div>
    </section>
    <section class="card card-pad">
        <h2>Stored underwriter responses</h2>
        <p class="muted">{{ $evidence['note'] }}</p>
        @if ($evidence['responses'] === 0)
            <p>No underwriter response is stored.</p>
        @else
            @foreach ($evidence['rows'] as $row)
                <p>{{ $row['organisation'] }}: {{ $row['accepted'] }} of {{ $row['submitted'] }} stored submissions are marked accepted. {{ $row['declined'] }} declined, {{ $row['referred'] }} referred, {{ $row['quoted'] }} quoted.</p>
            @endforeach
        @endif
    </section>
    <section class="card card-pad">
        <h2>Products</h2>
        <div class="workflow-grid">
            @foreach ($report['products'] as $product)
                <a class="workflow" href="{{ route('product-control.show', $product) }}">{{ $product->name }}</a>
            @endforeach
        </div>
    </section>
    </div>
@endsection
