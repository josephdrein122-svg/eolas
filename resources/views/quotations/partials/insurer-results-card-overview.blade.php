@php
    $insurerName = $result->insurer?->name ?? ($result->response_data['insurer_name'] ?? 'Not recorded');
    $schemeName = $result->scheme?->name ?? ($result->response_data['scheme'] ?? null);
    $quoted = $result->outcome?->value === 'quoted';
    $offered = $quoted && \App\Services\Quotes\OfferedMotorQuote::allows($result);
    $selected = $offered && (($quoteSelection->insurer_quote_option_id ?? null) === $result->id);
    $highlight = filled($result->cover_type) ? $result->cover_type : null;
    $shown = (isset($customerPrices) ? $customerPrices : app(\App\Services\Commercial\QuotedCustomerPrice::class))->display($result);
@endphp
<article
    @class(['insurer-card', 'is-recommended' => ! empty($recommended), 'is-quoted' => $quoted, 'is-selected' => $selected, 'is-muted' => ! $quoted])
    data-result-card
    data-status="{{ $result->outcome?->value }}"
    data-insurer="{{ $insurerName }}"
    data-scheme="{{ $schemeName }}"
    data-premium="{{ $quoted ? $shown['amount'] : '' }}"
    data-excess="{{ $result->excess }}"
    data-cover="{{ $result->cover_type }}"
    data-reference="{{ $result->external_reference }}"
    data-reason="{{ $result->reason_text }}"
>
    <div @class(['insurer-compare', 'is-compact' => blank($highlight)])>
        <div class="insurer-identity">
            @if (! empty($recommended) && $quoted)
                <p class="insurer-badge">Lowest price</p>
            @elseif ($selected)
                <p class="insurer-badge">Selected</p>
            @endif
            <h3>{{ $insurerName }}</h3>
            @if (filled($schemeName) || filled($result->response_data['scheme_id'] ?? null))
                <p>{{ $schemeName ?: 'Scheme' }}@if (filled($result->response_data['scheme_id'] ?? null)) / {{ $result->response_data['scheme_id'] }}@endif</p>
            @endif
        </div>
        <div class="insurer-price">
            @if ($quoted && ($shown['price']['pending_approval'] ?? false) === true && filled($shown['price']['proposed_price'] ?? null))
                <p class="insurer-premium">{{ money($shown['price']['proposed_price']) }} — Proposed</p>
                <p class="hint">Standard approved customer price {{ money($shown['price']['standard_total'] ?? $shown['amount']) }}</p>
            @else
                <p class="insurer-premium">{{ $quoted ? money($shown['amount']) : '—' }}</p>
            @endif
            @if ($quoted && ($shown['applied'] || filled($shown['price']['fee_label'] ?? null)))
                <p class="price-original">Insurer price {{ money($shown['original']) }}</p>
                @if (filled($shown['label']))
                    <p class="price-adjustment">{{ $shown['label'] }}</p>
                @endif
                @if (filled($shown['price']['fee_label'] ?? null) && ! str_contains((string) $shown['label'], (string) $shown['price']['fee_label']))
                    <p class="price-adjustment">{{ $shown['price']['fee_label'] }}</p>
                @endif
              
            @elseif ($quoted)
                <p style="font-size: 12px;">Annual premium</p>
            @endif
            @include('quotations.partials.aggregator-movement')
            @foreach ($shown['price']['rule_badges'] ?? [] as $badge)
                @if ($badge !== $shown['label'])
                    <p class="price-adjustment">{{ $badge }}</p>
                @endif
            @endforeach
            @if ($quoted && filled($shown['issue']) && auth()->user()?->hasPermission('products.configure'))
                <p class="price-issue">{{ $shown['issue'] }}</p>
            @endif
        </div>
        <div class="insurer-finance">
            <p>{{ $result->excess !== null ? money($result->excess) : 'Not returned' }}</p>
            <p style="font-size: 12px;">Total excess</p>
        </div>
        @if (filled($highlight))
            <div class="insurer-highlights">
                <p>{{ $highlight }}</p>
                <p>Cover returned by the insurer</p>
            </div>
        @endif
        @if ($quoted && auth()->user()?->hasPermission('quotes.create'))
            <div class="insurer-fee">
                @include('quotations.partials.fee-adjustment')
            </div>
        @endif
        <div class="insurer-actions">
            @if (($shown['excluded'] ?? false) === true)
                <p class="insurer-badge">Not offered by this brokerage</p>
                <p class="hint">{{ $shown['price']['exclusion_reason'] ?? 'A brokerage exclusion applies.' }} This is not an insurer decline.</p>
            @elseif (($shown['price']['selection_blocked'] ?? false) === true)
                <p class="insurer-badge">Manager referral required</p>
                <p class="hint">{{ $shown['price']['referral_reason'] ?? 'This offer needs a manager referral.' }}</p>
            @elseif ($offered && ! empty($selectable) && auth()->user()?->hasPermission('quotes.create') && (app(\App\Services\Sales\SalesDesk::class)->for(auth()->user(), $quotation)['can_authorise'] ?? false))
                @if ($selected)
                    <button class="btn btn-primary" type="button" disabled>Selected</button>
                    <form method="post" action="{{ route('quotations.clear-quote', $quotation) }}">
                        @csrf
                        <button class="quote-text-button" type="submit">Clear selection</button>
                    </form>
                @else
                    <form method="post" action="{{ route('quotations.select-quote', $quotation) }}">
                        @csrf
                        <input type="hidden" name="option" value="{{ $result->id }}">
                        <button class="btn btn-primary" type="submit">Select</button>
                    </form>
                @endif
            @elseif ($quoted)
                <p class="hint">{{ ! empty($selectable) ? 'This response cannot be selected.' : 'Earlier version only' }}</p>
            @endif
            
        </div>
    </div>
      <details class="price-breakdown">
                    <summary>Price breakdown</summary>
                    <dl>
                        <div><dt>Insurer premium</dt><dd>{{ money($shown['original']) }}</dd></div>
                        @if (($shown['price']['ipt_known'] ?? false) === true)
                            <div><dt>Insurer IPT</dt><dd>{{ money($shown['price']['ipt']) }}</dd></div>
                        @endif
                        @if (($shown['price']['fees_known'] ?? false) === true)
                            <div><dt>Insurer fees</dt><dd>{{ money($shown['price']['insurer_fees']) }}</dd></div>
                        @endif
                        @if (($shown['price']['broker_fee_known'] ?? false) === true)
                            <div><dt>Broker fee</dt><dd>{{ money((string) $result->broker_fee) }}</dd></div>
                        @endif
                        @php $salesDesk = app(\App\Services\Sales\SalesDesk::class)->for(auth()->user(), $quotation); @endphp
                        @if (($shown['price']['commission_discount'] ?? '0.00') !== '0.00' && ($salesDesk['view_commission'] ?? false))
                            <div><dt>Commission-funded discount</dt><dd>{{ money($shown['price']['commission_discount']) }}</dd></div>
                        @endif
                        @if (($shown['price']['broker_charge'] ?? '0.00') !== '0.00')
                            <div><dt>Authorised broker charge</dt><dd>{{ money($shown['price']['broker_charge']) }}</dd></div>
                        @endif
                        <div><dt>Customer price</dt><dd>{{ money($shown['amount']) }}</dd></div>
                    </dl>
                </details>
    <details class="insurer-details">
        <summary>View details</summary>
        <div class="insurer-detail-panel">
            @include('quotations.partials.insurer-result-groups')
            @include('quotations.partials.sales-actions')
        </div>
    </details>
    @if (filled($result->reason_text))
        <p class="insurer-reason">{{ $result->reason_text }}</p>
    @elseif ($result->outcome?->value === 'declined')
        <p class="insurer-reason">Declined — no reason supplied by insurer.</p>
    @endif
</article>
<style>
    [data-quote-workspace] .results-workspace .insurer-card {
            padding: 18px 0px;
    }
details.insurer-details summary {
    padding-left: 20px;
}
p.premium-delta {
    font-size: 12px !important;
}
details.price-breakdown summary {
    color: #0284c7;
    font-size: 12px;
    font-weight: 600;
    padding-left: 20px;
}
details.price-breakdown dl {
    max-width: 90%;
    margin: auto;
    font-size: 12px;
}
.price-breakdown dl > div {
    border-bottom: 1px solid #e5e7eb;
    padding: 6px 0;
}

.price-breakdown dl > div:last-child {
    border-bottom: none;
}
</style>
