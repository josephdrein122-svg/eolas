@if (is_array($openGiPreview ?? null) && (($openGiPreview['can_transmit'] ?? false) === true || $errors->has('confirmed') || $errors->has('open_gi')))
    <dialog class="open-gi-dialog" id="open-gi-send-dialog" @if ($errors->has('confirmed') || $errors->has('open_gi')) data-open-gi-reopen @endif>
        <h2>Send this prospect to the broker?</h2>
        <p>{{ $openGiPreview['customer'] }} · {{ $quotation->reference }}</p>
        <dl>
            <div><dt>Product</dt><dd>{{ $openGiPreview['product'] }}</dd></div>
            <div><dt>Open GI branch</dt><dd>{{ $openGiPreview['branch'] }}</dd></div>
            <div><dt>Brand</dt><dd>{{ $openGiPreview['brand'] !== '' ? $openGiPreview['brand'] : 'Not recorded' }}</dd></div>
            <div><dt>Selected insurer</dt><dd>{{ $openGiPreview['kind'] === 'selected_insurer' ? ($openGiPreview['insurer'] ?: 'Not recorded') : 'No insurer selected' }}</dd></div>
        </dl>
        <p class="open-gi-dialog-note">Some risk and insurer details may need to be completed manually in Open GI. Your full quotation will remain saved in Eòlas.</p>
        @if (($openGiPreview['missing'] ?? []) !== [])
            <p class="open-gi-dialog-error" role="alert">Some details are not filled. They will be left out. You can still send.</p>
            <ul>
                @foreach ($openGiPreview['missing'] as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>
        @endif
        <p>This creates a broker prospect. It does not take payment or issue a policy.</p>
        @if ($errors->has('confirmed') || $errors->has('open_gi'))
            <p class="open-gi-dialog-error" role="alert">{{ $errors->first('confirmed') ?: $errors->first('open_gi') }}</p>
        @endif
        @if (($openGiPreview['can_transmit'] ?? false) === true)
            <form id="open-gi-send-form" method="post" action="{{ route('quotations.open-gi-transfer', $quotation) }}">
                @csrf
                <input type="hidden" name="kind" value="{{ $openGiPreview['kind'] }}">
                <input type="hidden" name="confirmed" value="1">
                <button class="btn" type="button" data-open-gi-close>Cancel</button>
                <button class="btn btn-primary" type="submit">Send to Broker</button>
            </form>
        @else
            <button class="btn" type="button" data-open-gi-close>Close</button>
        @endif
    </dialog>
@endif
