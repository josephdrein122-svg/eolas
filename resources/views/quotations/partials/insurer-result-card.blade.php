@php
    $insurerName = $result->insurer?->name ?? ($result->response_data['insurer_name'] ?? 'Not recorded');
    $schemeName = $result->scheme?->name ?? ($result->response_data['scheme'] ?? null);
    $quoted = $result->outcome?->value === 'quoted';
    $offered = $quoted && \App\Services\Quotes\OfferedMotorQuote::allows($result);
    $selected = $offered && (($quoteSelection->insurer_quote_option_id ?? null) === $result->id);
    $highlight = filled($result->cover_type) ? $result->cover_type : null;
@endphp
<article
    @class(['insurer-card', 'is-recommended' => ! empty($recommended), 'is-quoted' => $quoted, 'is-selected' => $selected, 'is-muted' => ! $quoted])
    data-result-card
    data-status="{{ $result->outcome?->value }}"
    data-insurer="{{ $insurerName }}"
    data-scheme="{{ $schemeName }}"
    data-premium="{{ $quoted ? $result->total : '' }}"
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
            <p class="insurer-premium">{{ $quoted ? money($result->total) : '—' }}</p>
            @if ($quoted)
                <p>Annual premium</p>
            @endif
        </div>
        <div class="insurer-finance">
            <p>{{ $result->excess !== null ? money($result->excess) : 'Not returned' }}</p>
            <p>Total excess</p>
        </div>
        @if (filled($highlight))
            <div class="insurer-highlights">
                <p>{{ $highlight }}</p>
                <p>Cover returned by the insurer</p>
            </div>
        @endif
        <div class="insurer-actions">
            @if ($offered && ! empty($selectable) && auth()->user()?->hasPermission('quotes.create'))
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
                        <button class="btn btn-primary" type="submit">Select quote</button>
                    </form>
                @endif
            @elseif ($quoted)
                <p class="hint">{{ ! empty($selectable) ? 'This response cannot be selected.' : 'Earlier version only' }}</p>
            @endif
            <details class="insurer-details">
                <summary>View details</summary>
                <div class="insurer-detail-panel">
                    @include('quotations.partials.insurer-result-row')
                </div>
            </details>
        </div>
    </div>
    @if (filled($result->reason_text))
        <p class="insurer-reason">{{ $result->reason_text }}</p>
    @elseif ($result->outcome?->value === 'declined')
        <p class="insurer-reason">Declined — no reason supplied by insurer.</p>
    @endif
</article>
