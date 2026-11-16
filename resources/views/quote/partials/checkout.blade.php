@php
    $selection = $quotation?->latestVersion?->proposal_data['selection'] ?? [];
    $premium = (string) ($selection['premium'] ?? '0');
    $plan = isset($terms) ? $terms->monthly($premium) : null;
    $payment = $quotation?->latestVersion?->proposal_data['simulated_payment'] ?? null;
@endphp
<section class="compare-sheet">
    <h1>Simulated Worldpay</h1>
    <p>This records a practice payment for {{ $selection['insurer'] ?? 'the selected quotation' }}. It does not contact Worldpay, it does not send the quotation to Open GI, and it does not issue cover.</p>
    @if (is_array($payment))
        <div class="banner" role="status">Simulated {{ $payment['frequency'] === 'monthly' ? 'monthly' : 'annual' }} payment recorded for {{ money($payment['payable'] ?? null) }}. Card ending {{ $payment['card_last4'] ?? '----' }}.</div>
    @endif
    <article class="compare-row">
        <div>
            <h2>{{ $selection['insurer'] ?? 'Selected quotation' }}</h2>
            <p>{{ money($premium) }} per year</p>
        </div>
        <div>
            @if ($plan)
                <p>Pay in one go {{ money($terms->annualTotal($premium)) }}</p>
                <p>Or {{ money($plan['deposit']) }} deposit, then {{ $plan['count'] }} payments of {{ money($plan['instalment']) }}</p>
            @endif
        </div>
    </article>
    <form method="post" action="{{ route('quote.resume.update', $token) }}">
        @csrf
        <input type="hidden" name="company_website" value="" class="sr-only" tabindex="-1" autocomplete="off" aria-hidden="true">
        <fieldset>
            <legend>How do you want to pay?</legend>
            <label><input type="radio" name="frequency" value="annual" data-payment-frequency @checked(old('frequency', 'annual') === 'annual')> One payment</label>
            <label><input type="radio" name="frequency" value="monthly" data-payment-frequency @checked(old('frequency') === 'monthly')> Monthly instalments</label>
        </fieldset>
        @if (isset($terms))
            <blockquote data-dd-script @if (old('frequency') !== 'monthly') hidden @endif>{{ $terms->directDebitScript }}</blockquote>
        @endif
        <div class="field">
            <label for="cardholder">Name on the simulated card</label>
            <input id="cardholder" name="cardholder" value="{{ old('cardholder') }}" autocomplete="off">
        </div>
        <div class="field">
            <label for="card_last4">Last 4 digits</label>
            <input id="card_last4" name="card_last4" inputmode="numeric" maxlength="4" value="{{ old('card_last4') }}" autocomplete="off">
            <p class="hint">Do not enter a full card number. This is not sent to a payment provider.</p>
        </div>
        <label><input type="checkbox" name="understood" value="1" @checked(old('understood'))> I understand this is a simulated payment and cover has not started.</label>
        @error('understood')<p class="field-error">{{ $message }}</p>@enderror
        <div class="form-actions">
            <button class="btn btn-secondary" type="submit" name="direction" value="previous">Back</button>
            <button class="btn btn-primary" type="submit" name="direction" value="pay">Record simulated payment</button>
        </div>
    </form>
</section>
