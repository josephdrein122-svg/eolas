@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>Quote & Buy <x-info-tip>Quotations started by customers and imported from websites.</x-info-tip></h1>
            <p>Customer quotations for {{ $currentBrand->name }}.</p>
        </div>
    </header>
    <section class="stat-grid">
        <article class="card card-pad"><h2>Incomplete</h2><p>{{ $counts['incomplete'] }}</p></article>
        <article class="card card-pad"><h2>Quoted</h2><p>{{ $counts['quoted'] }}</p></article>
        <article class="card card-pad"><h2>Referrals</h2><p>{{ $counts['referrals'] }}</p></article>
        <article class="card card-pad"><h2>Declines</h2><p>{{ $counts['declines'] }}</p></article>
        <article class="card card-pad"><h2>Sales</h2><p>{{ $counts['sales'] }}</p></article>
    </section>
    <nav class="filters" aria-label="Quotation status">
        <a href="{{ route('quote-buy.index') }}" @class(['active' => request('status') === null])>All</a>
        @foreach (['draft' => 'Incomplete', 'quoted' => 'Quoted', 'referred' => 'Referrals', 'declined' => 'Declines', 'converted' => 'Sales'] as $value => $label)
            <a href="{{ route('quote-buy.index', ['status' => $value]) }}" @class(['active' => request('status') === $value])>{{ $label }}</a>
        @endforeach
    </nav>
    <section class="card"><div class="table-wrap"><table>
        <thead><tr><th>Reference</th><th>Customer</th><th>Product</th><th>Status</th><th>Source</th><th>Channel</th><th>Integration</th></tr></thead>
        <tbody>
        @forelse ($quotations as $quotation)
            <tr>
                <td><a href="{{ route('quotations.show', $quotation) }}">{{ $quotation->reference }}</a></td>
                <td>@if ($quotation->customer)<a href="{{ route('customers.show', $quotation->customer) }}">{{ $quotation->customer->display_name }}</a>@else Not yet provided @endif</td>
                <td>{{ $quotation->product->name }}</td>
                <td>{{ $quotation->status->label() }}</td>
                <td>{{ $quotation->source_website ?: $quotation->source }}</td>
                <td>{{ $quotation->sales_channel ?: '—' }}</td>
                <td>
                    @if ($quotation->externalReferences->contains(fn ($reference) => $reference->system === 'brooms' && $reference->external_type === 'policy'))
                        BROOMS recorded
                    @elseif ($quotation->latestVersion?->proposal_data['demonstration'] ?? false)
                        Recorded
                    @else
                        {{ $quotation->payment_status?->label() ?? '—' }}
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="7" class="empty">No quotations yet.</td></tr>
        @endforelse
        </tbody>
    </table></div>{{ $quotations->links() }}</section>
    <section class="card card-pad">
        <h2>Details still to be supplied</h2>
        <ul>
            @foreach (config('quote.missing_references', []) as $item)
                <li>{{ $item }}</li>
            @endforeach
        </ul>
    </section>
@endsection
