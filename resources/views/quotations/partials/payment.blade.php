<div class="pay-layout">
    <section class="card card-pad pay-card">
        <div class="pay-heading">
            <x-icon name="finance" />
            <div>
                <h2>Simulated Worldpay</h2>
                <p>This records a practice payment. It does not contact Worldpay, it does not send the quotation to Open GI, and it does not issue cover.</p>
            </div>
        </div>
        @php $payment = $quotation->latestVersion?->proposal_data['simulated_payment'] ?? null; @endphp
        @if (is_array($payment))
            <div class="banner" role="status">Simulated {{ $payment['frequency'] === 'monthly' ? 'monthly' : 'annual' }} payment recorded for {{ money($payment['payable'] ?? null) }}. Card ending {{ $payment['card_last4'] ?? '----' }}. Open GI: not sent.</div>
        @endif
        @if ($premiums === [])
            <p class="empty-state">No insurer price is stored, so there is nothing to collect.</p>
        @else
            @php
                $selectedKey = old('premium_key', array_key_first($premiums));
                $selected = $premiums[$selectedKey] ?? reset($premiums);
                $monthly = $terms->monthly($selected['amount']);
            @endphp
            <form method="post" action="{{ route('quotations.simulated-payment', $quotation) }}">
                @csrf
                <div class="field">
                    <label for="premium_key">Price to collect</label>
                    <select id="premium_key" name="premium_key" data-premium-select>
                        @foreach ($premiums as $key => $premium)
                            @php $plan = $terms->monthly($premium['amount']); @endphp
                            <option value="{{ $key }}" @selected($selectedKey === $key) data-annual="{{ money($terms->annualTotal($premium['amount'])) }}" data-deposit="{{ money($plan['deposit']) }}" data-count="{{ $plan['count'] }}" data-instalment="{{ money($plan['instalment']) }}" data-fee="{{ money($plan['fee']) }}" data-extra="{{ money($plan['extra']) }}" data-total="{{ money($plan['total']) }}">{{ $premium['label'] }} · {{ money($premium['amount']) }}</option>
                        @endforeach
                    </select>
                </div>
                <fieldset>
                    <legend>How will the customer pay?</legend>
                    <div class="pay-choices">
                        <label class="pay-choice">
                            <input type="radio" name="frequency" value="annual" data-payment-frequency @checked(old('frequency', 'annual') === 'annual')>
                            <span>
                                <strong>One payment</strong>
                                <small data-pay-annual>{{ money($terms->annualTotal($selected['amount'])) }}</small>
                            </span>
                        </label>
                        <label class="pay-choice">
                            <input type="radio" name="frequency" value="monthly" data-payment-frequency @checked(old('frequency') === 'monthly')>
                            <span>
                                <strong>Monthly instalments</strong>
                                <small data-pay-monthly>{{ money($monthly['deposit']) }} deposit, then {{ $monthly['count'] }} payments of {{ money($monthly['instalment']) }}</small>
                            </span>
                        </label>
                    </div>
                </fieldset>
                <p class="pay-note" data-pay-note>Instalment fee <span data-pay-fee>{{ money($monthly['fee']) }}</span>. Extra payment <span data-pay-extra>{{ money($monthly['extra']) }}</span>. Monthly total payable <span data-pay-total>{{ money($monthly['total']) }}</span>.</p>
                <div class="pay-script">
                    <h3>What to say</h3>
                    <blockquote>{{ $terms->salesScript }}</blockquote>
                    <blockquote data-dd-script @if (old('frequency') !== 'monthly') hidden @endif>{{ $terms->directDebitScript }}</blockquote>
                </div>
                <label class="pay-confirm"><input type="checkbox" name="script_confirmed" value="1" @checked(old('script_confirmed'))> I have read the required script to the customer.</label>
                @error('script_confirmed')<p class="field-error">{{ $message }}</p>@enderror
                <div class="pay-card-fields">
                    <div class="field">
                        <label for="cardholder">Name on the card</label>
                        <input id="cardholder" name="cardholder" value="{{ old('cardholder') }}" autocomplete="off">
                    </div>
                    <div class="field">
                        <label for="card_last4">Last 4 digits</label>
                        <input id="card_last4" name="card_last4" inputmode="numeric" maxlength="4" value="{{ old('card_last4') }}" autocomplete="off">
                        <p class="hint">Do not enter a full card number. This is not sent to a payment provider.</p>
                    </div>
                </div>
                <button class="btn btn-primary" type="submit">Record payment</button>
            </form>
        @endif
    </section>
    @if ($canManageTerms)
        <section class="card card-pad">
            <h2>Deposit, instalments and scripts</h2>
            <p>These settings apply to every quotation for this brand. <x-info-tip>Replace the scripts with the wording the firm wants agents to read.</x-info-tip></p>
            @include('quotations.partials.terms-form', ['action' => route('quotations.payment-terms', $quotation)])
        </section>
    @endif
</div>
