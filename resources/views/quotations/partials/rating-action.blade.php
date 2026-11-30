@php
    $liveConnection = ($motorDiagnostic['environment'] ?? 'uat') === 'live';
    $canRate = ($motorDiagnostic['can_rate'] ?? false) === true;
    $riskReady = ($motorDiagnostic['ready'] ?? false) === true;
    $ratingOpen = ($motorDiagnostic['open'] ?? false) === true;
    $withoutAbi = ($motorDiagnostic['without_abi'] ?? false) === true;
    $quoteReady = $canRate && $riskReady;
    $nvtRating = ($motorDiagnostic['provider'] ?? '') === 'nvt';
@endphp
@if ($nvtRating)
    @if (($motorDiagnostic['rating_state'] ?? '') === 'pending')
        <p class="quote-dock-note">NVT rating is not available for this branch yet. The saved quotation is kept. No insurer is contacted.</p>
    @elseif ($quoteReady)
        <form method="post" action="{{ route('quotations.agent.motor-quote', $quotation) }}" data-wait="Requesting insurer prices">
            @csrf
            <button class="btn btn-primary" type="submit">Get insurer quotes</button>
        </form>
    @else
        <button class="btn btn-primary" type="button" disabled>Get insurer quotes</button>
    @endif
@elseif ($quoteReady)
    <form method="post" action="{{ route('quotations.agent.motor-quote', $quotation) }}" data-wait="Requesting insurer prices">
        @csrf
        <button class="btn btn-primary" type="submit">Get insurer quotes</button>
    </form>
@elseif ($canRate && $withoutAbi && ! $liveConnection)
    <form method="post" action="{{ route('quotations.agent.motor-quote', $quotation) }}" data-wait="Requesting insurer prices">
        @csrf
        <p>No verified ABI code is stored. <x-info-tip>A request without an ABI code is not a valid insurer quote.</x-info-tip></p>
        <label class="field"><input type="checkbox" name="confirm_without_abi" value="1" required> Send this request without an ABI code.</label>
        <button class="btn btn-primary" type="submit">Send without an ABI code</button>
    </form>
@else
    <button class="btn btn-primary" type="button" disabled>Get insurer quotes</button>
    @if (! $ratingOpen && ! $nvtRating)
        <p class="quote-dock-note">Insurer rating is not available in this environment.</p>
    @elseif (! $canRate)
        <p class="quote-dock-note">{{ $liveConnection ? 'Get insurer quotes is limited to an authorised agent.' : 'Get insurer quotes is limited to an authorised agent in this environment.' }}</p>
    @endif
@endif
