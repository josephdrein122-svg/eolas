<div class="quote-dock-clearance" aria-hidden="true"></div>
<div class="quote-dock quote-dock-results">
    @if (! empty($quoteSelection))
        <p class="quote-dock-note">
            <strong>Selected: {{ $quoteSelection->insurer_name }} — {{ money((string) $quoteSelection->annual_premium) }}</strong>
            @if (! empty($selectionNeedsReview))
                <span>This selection is from an earlier rating and needs review before it is treated as current.</span>
            @endif
        </p>
        <div class="quote-dock-actions">
            <a class="btn" href="{{ route('quotations.purchase', $quotation) }}">Continue to purchase</a>
            @if (! empty($simulateHandoff) && auth()->user()?->hasPermission('quotes.create'))
                <form method="post" action="{{ route('quotations.handoff', $quotation) }}">
                    @csrf
                    <input type="hidden" name="kind" value="selected_insurer">
                    <input type="hidden" name="confirmed" value="1">
                    <button class="btn btn-primary" type="submit">Send to Broker</button>
                </form>
            @else
                <button class="btn btn-primary" type="button" disabled>Send to Broker</button>
            @endif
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
