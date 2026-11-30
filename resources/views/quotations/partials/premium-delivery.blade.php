@if (! empty($quoteSelection) && is_array($premiumCard ?? null))
    <dialog class="premium-dialog" id="premium-delivery" @if (session('premium_delivery')) data-open @endif aria-labelledby="premium-delivery-title">
        <div class="premium-head">
            <div>
                <p class="eyebrow">Premium delivery</p>
                <h2 id="premium-delivery-title">Read this to the customer</h2>
                <p class="premium-subtitle">{{ $quotation->customer?->display_name ?? 'Customer' }} · <strong>{{ $quoteSelection->insurer_name }}</strong></p>
            </div>
            <span class="premium-chip"><span class="premium-dot"></span>Quote selected</span>
        </div>
        <div class="premium-body">
            <div class="script-list">
                @foreach ($premiumCard['rows'] as $row)
                    <div @class(['script-row', 'is-wide' => $row['wide']])>
                        <span class="script-row-lbl">{{ $row['label'] }}</span>
                        <span class="script-row-val">{{ $row['value'] }}</span>
                    </div>
                @endforeach
            </div>
            <div class="price-hero">
                <div>
                    <p class="price-hero-kicker">Here is the price</p>
                    <p class="price-hero-copy">{{ $premiumCard['price'] }}</p>
                </div>
                <p class="price-hero-figure">{{ $premiumCard['figure'] }}</p>
            </div>
            @if (is_array($premiumCard['conditional']))
                <div class="conditional-block">
                    <p class="conditional-title">{{ $premiumCard['conditional']['title'] }}</p>
                    <p>{{ $premiumCard['conditional']['body'] }}</p>
                </div>
            @endif
        </div>
        <div class="premium-foot">
            <p class="footer-note"><strong>Delivered Premium</strong> closes this and leaves the selection in place. You can still choose another insurer. <strong>Send to Broker</strong> opens the existing transfer. It does not bind cover.</p>
            <div class="footer-actions">
                <button class="btn-secondary" type="button" data-premium-close>Delivered Premium</button>
                <button class="btn-gradient" type="button" data-premium-send>Send to Broker</button>
            </div>
        </div>
    </dialog>
@endif
