@php
    $storedQuotes = collect($quotation->latestVersion?->options ?? []);
@endphp
@if (is_array($sourcing ?? null))
    @include('quotations.partials.quotation-sourcing', ['sourcingPart' => 'market'])
@elseif ($storedQuotes->isNotEmpty())
    @php
        $boardRegistration = trim((string) ($answers['vehicle']['registration'] ?? ($quotation->latestVersion?->proposal_data['motor_risk']['values']['registration'] ?? '')));
        $boardSource = $quotation->product?->code === 'taxi' ? 'NVT' : 'Panel';
        $boardPrices = app(\App\Services\Commercial\QuotedCustomerPrice::class);
        $boardPrices->prepare($storedQuotes);
        $boardRows = $storedQuotes->sortBy(fn ($result): string => $result->outcome?->value === 'quoted' && is_numeric($result->total) ? $boardPrices->display($result)['amount'] : '999999999.99')->values();
    @endphp
    <article class="quote-panel quote-board" id="insurer-quotations">
        <header class="quote-board-head">
            <div>
                <h2>Insurer quotations ({{ $boardSource }})</h2>
                <p>Available quotes for this {{ $quotation->product?->name ?? 'risk' }}@if ($boardRegistration !== '') ({{ $boardRegistration }})@endif.</p>
            </div>
            <div class="quote-board-tools">
                <label class="quote-board-sort">Sort
                    <select data-quote-sort data-plain aria-label="Sort quotations">
                        <option value="premium">Lowest premium</option>
                        <option value="insurer">Insurer</option>
                        <option value="excess">Total excess</option>
                    </select>
                </label>
                <a class="quote-board-refresh" href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => 'results']) }}">Refresh rate</a>
                <a class="quote-board-refresh" href="{{ route('quotations.cover', $quotation) }}">Compare cover</a>
            </div>
        </header>
        <table class="quote-board-table">
            <thead>
                <tr>
                    <th>Source</th>
                    <th>Insurer &amp; scheme</th>
                    <th>Annual premium</th>
                    <th>Total excess</th>
                    <th>Status</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($boardRows as $result)
                    @php
                        $boardName = $result->response_data['insurer_name'] ?? $result->insurer?->name ?? 'Insurer';
                        $boardScheme = trim(collect([$result->response_data['scheme'] ?? null, $result->response_data['scheme_id'] ?? null])->filter(fn (mixed $part): bool => filled($part))->implode(' / '));
                        $boardSelected = ($quoteSelection->insurer_quote_option_id ?? null) === $result->id;
                        $boardStatus = $boardSelected ? 'Selected' : ($result->outcome?->label() ?? 'Stored');
                        $boardShown = $boardPrices->display($result);
                        $boardSourceLabel = match ($result->provider) {
                            'nvt' => 'NVT',
                            'open_gi' => 'Open GI',
                            default => 'Stored',
                        };
                    @endphp
                    <tr @class(['is-selected' => $boardSelected]) @if ($loop->index >= 5) hidden @endif data-premium="{{ $result->outcome?->value === 'quoted' ? $boardShown['amount'] : '' }}" data-insurer="{{ $boardName }}" data-excess="{{ is_numeric($result->excess) ? $result->excess : '' }}">
                        <td><span class="quote-source">{{ $boardSourceLabel }}</span></td>
                        <td>
                            <strong>{{ $boardName }}</strong>
                            @if ($boardScheme !== '')
                                <small>{{ $boardScheme }}</small>
                            @endif
                        </td>
                        <td>
                            {{ $result->outcome?->value === 'quoted' ? money($boardShown['amount']) : (is_numeric($result->total) ? money((string) $result->total) : '—') }}
                            @if ($boardShown['applied'])
                                <small class="price-original">Insurer price {{ money($boardShown['original']) }}</small>
                                <small class="price-adjustment">{{ $boardShown['label'] }}</small>
                            @endif
                        </td>
                        <td>{{ is_numeric($result->excess) ? money((string) $result->excess) : '—' }}</td>
                        <td><span @class(['quote-status', 'is-selected' => $boardSelected, 'is-declined' => $result->outcome?->value === 'declined', 'is-quoted' => $result->outcome?->value === 'quoted' && ! $boardSelected])>{{ $boardStatus }}</span></td>
                        <td>
                            @if (! $boardSelected && \App\Services\Quotes\OfferedMotorQuote::allows($result) && auth()->user()?->hasPermission('quotes.create'))
                                <form method="post" action="{{ route('quotations.select-quote', $quotation) }}">
                                    @csrf
                                    <input type="hidden" name="option" value="{{ $result->id }}">
                                    <button class="btn" type="submit">Use this quote</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if ($boardRows->count() > 5)
            <nav class="quote-board-pages" aria-label="Insurer quotation pages">
                <button type="button" data-quote-page="previous" disabled>Previous</button>
                <span data-quote-page-status>1 of {{ (int) ceil($boardRows->count() / 5) }}</span>
                <button type="button" data-quote-page="next">Next</button>
            </nav>
        @endif
    </article>
@else
    <p>No insurer quotation is stored for this risk yet.</p>
@endif
