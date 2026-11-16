<dl class="quote-figures">
    <div><dt>Insurance product</dt><dd>{{ $quotation->product?->name ?? 'Private Car' }}</dd></div>
    <div><dt>Quotation status</dt><dd>{{ $quotation->status->label() }}</dd></div>
    <div><dt>Current version</dt><dd>{{ $quotation->latestVersion?->version_number ?? '—' }}</dd></div>
    <div><dt>Assigned agent</dt><dd>{{ $quotation->creator?->name ?? 'Not recorded' }}</dd></div>
    <div><dt>Broker</dt><dd>{{ $quotation->brand?->name ?? 'Not recorded' }}</dd></div>
    <div><dt>Ionad Autofill</dt><dd>{{ $ionadCode['availability'] ?? 'Unavailable' }}</dd></div>
    <div><dt>Ionad code</dt><dd>{{ $ionadCode['state'] ?? 'Unavailable' }}</dd></div>
</dl>
@if (($ionadCode['waiting'] ?? false) === true)
    <form method="post" action="{{ route('quotations.ionad-code.revoke', $quotation) }}">
        @csrf
        @method('DELETE')
        <button class="btn" type="submit">Revoke Ionad code</button>
    </form>
@endif
@if (($privateCarProvider ?? ($quotation->product?->code === 'private_car' ? app(\App\Services\Motor\PrivateCarProvider::class)->rating($quotation->brand) : null)) === 'nvt')
    <p>Saved answers stay on the quotation. An NVT code is sent only when that answer has one. Industry and a sporting profession stay on the quotation and are not sent.</p>
@else
    <p>Answers chosen from a retrieved Open GI list can be identified for rating. Other answers are saved with the quotation and are not confirmed for insurer rating.</p>
@endif
