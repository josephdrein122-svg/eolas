<section class="ionad-panel" aria-labelledby="ionad-autofill-title">
    <div class="ionad-panel-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M7 7h10v10H7z"/><path d="M4 10V4h6M20 14v6h-6"/></svg>
        <h2 id="ionad-autofill-title">Ionad Autofill</h2>
        <p @class(['ionad-status', 'is-off' => $ionad['status'] === 'Unavailable', 'is-wait' => $ionad['connection'] === 'Not connected'])>
            <i></i>
            <span>Status: <strong>{{ $ionad['status'] }}</strong>@if ($ionad['status'] === 'API ready') · {{ $ionad['connection'] }}@if ($ionad['expires_at']) until {{ $ionad['expires_at'] }}@endif @endif</span>
        </p>
    </div>
    <p class="ionad-label">Quote Reference</p>
    <p class="ionad-reference"><input id="quote-reference" readonly value="{{ $quotation->reference }}" aria-label="Quote reference"></p>
    <p class="ionad-meta">{{ $quotation->product?->name ?? 'Private Car' }} · Version {{ $quotation->latestVersion?->version_number ?? '—' }}</p>
    <div class="ionad-actions">
        <button class="btn ionad-copy" type="button" data-copy="quote-reference">Copy Reference</button>
        @if ($ionad['enabled'])
            <form method="post" action="{{ route('ionad.token') }}">
                @csrf
                <button class="btn" type="submit">{{ $ionad['connection'] === 'Connected' ? 'Approve again' : 'Connect to Eòlas' }}</button>
            </form>
            @if ($ionad['connection'] === 'Connected')
                <form method="post" action="{{ route('ionad.token.revoke') }}">
                    @csrf
                    @method('DELETE')
                    <button class="btn" type="submit">Revoke connection</button>
                </form>
            @endif
        @endif
    </div>
    <p class="ionad-help">Open Ionad Car Autofill, choose Connect to Eòlas, then reopen the extension. It connects through this signed-in session. Retrieve this reference and fill each page after reviewing every mapped and manual field. You check the answers and submit the Ionad quotation yourself.</p>
    @if (session('ionad_grant'))
        <p class="ionad-help">The extension can finish connecting. You do not need to copy a token.</p>
    @endif
</section>
