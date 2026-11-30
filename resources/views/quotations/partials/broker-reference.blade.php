@php
    $brokerReference = $quotation->operationalBrokerReference();
    $openGiState = is_array($openGiPreview ?? null) ? ($openGiPreview['transfer_state'] ?? null) : null;
    $genuine = filled($quotation->provider_broker_reference) && $openGiState === 'confirmed';
@endphp
@if (filled($brokerReference) || $openGiState === 'unknown')
    <div class="broker-ref">
        @if (filled($brokerReference))
            <span>Broker Ref</span>
            <strong>{{ $brokerReference }}</strong>
            <button type="button" class="btn" data-copy="{{ $brokerReference }}"><x-icon name="copy" width="16" height="16" /> Copy</button>
        @endif
        @if ($genuine && ! filled($quotation->purchased_broker_reference))
            <small>Prospect created in Open GI</small>
        @elseif ($genuine && filled($quotation->purchased_broker_reference))
            <small>Payment successful</small>
            <small>Open GI prospect {{ $quotation->provider_broker_reference }}</small>
            @if (filled($quotation->provider_policy_reference))
                <small>Open GI prospect policy {{ $quotation->provider_policy_reference }}</small>
            @endif
        @elseif ($openGiState === 'unknown' || $openGiState === 'pending')
            <small>Transfer outcome unknown — requires reconciliation</small>
        @elseif (filled($quotation->purchased_broker_reference))
            <small>Payment successful</small>
            @if (filled($quotation->simulated_broker_reference) && $quotation->simulated_broker_reference !== $quotation->purchased_broker_reference)
                <small>Earlier handoff {{ $quotation->simulated_broker_reference }}</small>
            @endif
        @elseif (filled($quotation->simulated_broker_reference))
            <small>Broker handoff</small>
        @endif
        @if ($genuine && filled($quotation->simulated_broker_reference))
            <small>Earlier reference {{ $quotation->simulated_broker_reference }}</small>
        @endif
    </div>
@endif
