<div class="quote-dock-clearance" aria-hidden="true"></div>
<div class="quote-dock quote-dock-results">
    @if (! empty($quoteSelection))
        <p class="quote-dock-note">
            <strong>Selected: {{ $quoteSelection->insurer_name }} — {{ money((string) $quoteSelection->annual_premium) }}</strong>
            @php
                $dockOption = $quoteSelection->option;
                $dockPrices = $customerPrices ?? app(\App\Services\Commercial\QuotedCustomerPrice::class);
                $dockPrice = $dockOption ? $dockPrices->display($dockOption) : null;
            @endphp
            @if (is_array($dockPrice) && ($dockPrice['price']['pending_approval'] ?? false) === true)
                <span>{{ money($dockPrice['price']['proposed_price'] ?? $dockPrice['amount']) }} — Proposed. {{ $dockPrice['price']['fee_label'] ?? 'Awaiting manager approval' }}</span>
            @elseif (is_array($dockPrice) && filled($dockPrice['price']['fee_label'] ?? null))
                <span>{{ $dockPrice['price']['fee_label'] }}</span>
            @endif
            @if (! empty($selectionNeedsReview))
                <span>This selection is from an earlier rating and needs review before it is treated as current.</span>
            @endif
        </p>
        <div class="quote-dock-actions">
            <a class="btn" href="{{ route('quotations.purchase', $quotation) }}">Continue to purchase</a>
            @include('quotations.partials.open-gi-action', ['label' => 'Send to Broker', 'class' => 'btn btn-primary'])
        </div>
    @else
        <p class="quote-dock-note"><strong>No insurer selected</strong></p>
        <div class="quote-dock-actions">
            <a class="btn" href="{{ route('quotations.index') }}">Save quotation</a>
            @if (! empty($simulateHandoff) && auth()->user()?->hasPermission('quotes.create'))
                <details class="handoff-confirm">
                    <summary class="btn btn-primary">Send to Broker without insurer selection</summary>
                    <div>
                        <h2>Send quotation to broker without selecting an insurer?</h2>
                        <p>The completed risk will be prepared for transfer so you can continue obtaining quotations directly through the broker system. No insurer quotation will be selected in Eòlas.</p>
                        <form method="post" action="{{ route('quotations.handoff', $quotation) }}">
                            @csrf
                            <input type="hidden" name="kind" value="no_insurer">
                            <a class="btn" href="{{ request()->fullUrl() }}">Cancel</a>
                            <button class="btn btn-primary" type="submit" name="confirmed" value="1">Continue without insurer</button>
                        </form>
                    </div>
                </details>
            @endif
        </div>
    @endif
</div>
