@php
    $aggregatorRates = is_array($quotation->latestVersion?->proposal_data['aggregator']['rates'] ?? null)
        ? $quotation->latestVersion->proposal_data['aggregator']['rates']
        : [];
    $onlineRate = collect($aggregatorRates)
        ->filter(fn (mixed $rate): bool => is_array($rate) && is_numeric($rate['premium'] ?? null))
        ->sortBy(fn (array $rate): float => (float) $rate['premium'])
        ->first();
    $systemAmount = null;

    if ($quoted && is_array($onlineRate)) {
        $proposed = ($shown['price']['pending_approval'] ?? false) === true ? ($shown['price']['proposed_price'] ?? null) : null;
        $systemAmount = is_numeric($proposed) ? (string) $proposed : (is_numeric($shown['amount'] ?? null) ? (string) $shown['amount'] : null);
    }

    $movement = null;

    if (is_array($onlineRate) && is_numeric($systemAmount)) {
        $difference = round((float) $systemAmount - (float) $onlineRate['premium'], 2);

        $movement = [
            'direction' => $difference < 0 ? 'lower' : ($difference > 0 ? 'higher' : 'same'),
            'amount' => number_format(abs($difference), 2, '.', ''),
        ];
    }
@endphp
@if (is_array($movement))
    <p @class(['premium-delta', 'is-'.$movement['direction']])>
        @if ($movement['direction'] === 'lower')
            <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 2.5v9M4.5 8.5 8 12.5l3.5-4" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
            {{ money($movement['amount']) }} lower
        @elseif ($movement['direction'] === 'higher')
            <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 13.5v-9M4.5 7.5 8 3.5l3.5 4" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
            {{ money($movement['amount']) }} higher
        @else
            Same as the online price
        @endif
    </p>
@endif
