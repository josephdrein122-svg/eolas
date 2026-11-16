<section class="card card-pad">
    <h2>Rules preview</h2>
    <p>This uses the same resolver that is stored on a new quotation. It does not call an insurer, and it does not change a premium or an issued policy.</p>
    <form method="post" action="{{ route('product-control.simulation', $product) }}">
        @csrf
        <div class="form-grid">
            <div class="field"><label for="sample_amount">Sample amount</label><input id="sample_amount" name="sample_amount" inputmode="decimal" value="1000"></div>
            <div class="field"><label for="sim_postcode">Postcode</label><input id="sim_postcode" name="postcode" maxlength="12"></div>
            <div class="field"><label for="vehicle_age">Vehicle age</label><input id="vehicle_age" name="vehicle_age" inputmode="numeric"></div>
            <div class="field"><label for="vehicle_value">Vehicle value</label><input id="vehicle_value" name="vehicle_value" inputmode="decimal"></div>
            <div class="field"><label for="referral_amount">Referral amount</label><input id="referral_amount" name="referral_amount" inputmode="decimal"></div>
            <div class="field"><label for="sim_insurer">Insurer</label>
                <select id="sim_insurer" name="insurer_id"><option value="">Any</option>@foreach ($schemes->unique('insurer_id') as $scheme)<option value="{{ $scheme->insurer_id }}">{{ $scheme->insurer->name }}</option>@endforeach</select>
            </div>
            <div class="field"><label for="sim_scheme">Scheme</label>
                <select id="sim_scheme" name="scheme_id"><option value="">Any</option>@foreach ($schemes as $scheme)<option value="{{ $scheme->id }}">{{ $scheme->name }}</option>@endforeach</select>
            </div>
            <div class="field"><label for="sim_channel">Channel</label>
                <select id="sim_channel" name="channel"><option value="">Any</option><option value="direct">Direct</option><option value="telephone">Telephone</option><option value="aggregator">Aggregator</option><option value="broker">Broker</option></select>
            </div>
            <div class="field"><label for="sim_transaction">Transaction</label>
                <select id="sim_transaction" name="transaction_type"><option value="">Any</option><option value="new_business">New business</option><option value="renewal">Renewal</option><option value="mta">Mid-term adjustment</option></select>
            </div>
        </div>
        <button class="btn btn-primary" type="submit">Preview rules</button>
    </form>
</section>
@if ($simulation)
    <section class="card card-pad">
        <h2>Preview result</h2>
        <p>Configuration version {{ $simulation['version'] }}. Insurer premium changed: no.</p>
        <h3>Local fees</h3>
        @forelse ($simulation['fees'] as $fee)
            <p>{{ $fee['name'] }} · version {{ $fee['version'] }} · {{ money($fee['amount']) }}. {{ $fee['reason'] }}</p>
        @empty
            <p class="muted">No local fee applies to this sample.</p>
        @endforelse
        <h3>Discount</h3>
        @if ($simulation['discount'])
            <p>{{ $simulation['discount']['name'] }} · {{ money($simulation['discount']['amount']) }}. {{ $simulation['discount']['reason'] }}</p>
        @else
            <p class="muted">No single applicable discount. Overlapping discounts are not added together.</p>
        @endif
        @foreach ($simulation['recorded'] as $recorded)
            <p>{{ $recorded['name'] }}. {{ $recorded['reason'] }}</p>
        @endforeach
        <h3>Eligibility and availability</h3>
        @foreach ($simulation['eligibility'] as $decision)
            <p>{{ $decision['name'] }} @if (! empty($decision['outcome'])) · {{ ucfirst($decision['outcome']) }} @endif. {{ $decision['reason'] }}</p>
        @endforeach
        <p>Local insurer availability: {{ $simulation['availability']['state'] }}. {{ $simulation['availability']['reason'] }}</p>
        @foreach ($simulation['conflicts'] as $conflict)
            <p>{{ $conflict }}</p>
        @endforeach
    </section>
@endif
