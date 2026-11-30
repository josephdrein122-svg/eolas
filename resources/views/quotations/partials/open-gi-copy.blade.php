@if (filled($quotation->provider_broker_reference))
    @php $openGiReference = \App\Support\BrokerReference::stem((string) $quotation->provider_broker_reference); @endphp
    <span class="quote-broker-chip">
        <span class="quote-broker-kicker">Open GI</span>
        <strong class="quote-broker-ref">{{ $openGiReference }}</strong>
        <button class="quote-copy-ref" type="button" data-copy="{{ $openGiReference }}" data-copy-icon title="Copy Open GI reference — {{ $openGiReference }}" aria-label="Copy Open GI reference — {{ $openGiReference }}">
            <x-icon class="icon-copy" name="copy" />
            <x-icon class="icon-check" name="check" />
        </button>
    </span>
@endif
