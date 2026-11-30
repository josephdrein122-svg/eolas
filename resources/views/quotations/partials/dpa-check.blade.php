@if (is_array($dpaCheck ?? null))
<dialog class="dpa-dialog" data-dpa-check="{{ $quotation->id }}" aria-labelledby="dpa-title">
    <div data-dpa-ask>
        <p class="quote-kicker">Data protection</p>
        <h2 id="dpa-title">Have you completed the DPA check?</h2>
        <p>Confirm the customer before you continue with this quotation.</p>
        <div class="dpa-actions">
            <button class="btn btn-primary" type="button" data-dpa-yes>Yes</button>
            <button class="btn" type="button" data-dpa-no>No</button>
        </div>
    </div>
    <div data-dpa-values hidden>
        <p class="quote-kicker">Data protection</p>
        <h2>Check these details with the customer</h2>
        <h3>Policyholder <span>3 point check</span></h3>
        <dl>
            @foreach ($dpaCheck['policyholder'] as $point)
                <div><dt>{{ $point['label'] }}</dt><dd>{{ $point['value'] }}</dd></div>
            @endforeach
        </dl>
        <h3>Third party <span>5 point check</span></h3>
        <p>Complete the policyholder DPA first.</p>
        <dl>
            @foreach ($dpaCheck['third_party'] as $point)
                <div><dt>{{ $point['label'] }}</dt><dd>{{ $point['value'] }}</dd></div>
            @endforeach
        </dl>
        <div class="dpa-actions">
            <button class="btn btn-primary" type="button" data-dpa-done>I've checked these</button>
        </div>
    </div>
</dialog>
@endif
