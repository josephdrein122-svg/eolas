@php
    $sales = app(\App\Services\Sales\SalesDesk::class)->for(auth()->user(), $quotation);
    $approvals = $sales['approvals'][$result->id] ?? collect();
    $pending = $approvals->first(fn ($approval) => in_array($approval->status, ['pending', 'escalated'], true));
    $breakdown = is_array($pending?->funding_breakdown) ? $pending->funding_breakdown : [];
    $proposed = $pending?->proposed_price ?? ($shown['price']['proposed_price'] ?? null);
    $referrals = $sales['referrals'][$result->id] ?? collect();
    $openReferral = $referrals->first(fn ($referral) => ! in_array($referral->status, ['approved', 'rejected'], true));
@endphp
@if ($pending || ($shown['price']['pending_approval'] ?? false) === true)
    <p class="sales-note">{{ $shown['price']['approval_message'] ?? 'Manager approval required.' }}</p>
    <p class="hint">Insurer premium {{ money($shown['original']) }}. Standard customer price {{ money($shown['price']['standard_total'] ?? $shown['amount']) }}.@if ($proposed) Proposed customer price {{ money($proposed) }} is not an approved offer.@endif</p>
    @if (($sales['can_decide'] ?? false) && $pending && $pending->requested_by !== auth()->id())
        @if ($breakdown !== [])
            <dl class="fee-funding">
                <div><dt>Insurer premium</dt><dd>{{ money($breakdown['insurer_premium'] ?? $shown['original']) }}</dd></div>
                <div><dt>Payable to insurer</dt><dd>{{ filled($breakdown['remittance'] ?? null) ? money($breakdown['remittance']) : 'Not returned' }}</dd></div>
                <div><dt>Insurer IPT</dt><dd>{{ filled($breakdown['ipt'] ?? null) ? money($breakdown['ipt']) : 'Not returned' }}</dd></div>
                <div><dt>Insurer fees</dt><dd>{{ filled($breakdown['insurer_fees'] ?? null) ? money($breakdown['insurer_fees']) : 'Not returned' }}</dd></div>
                <div><dt>Commission receivable</dt><dd>{{ filled($breakdown['commission_receivable'] ?? null) ? money($breakdown['commission_receivable']) : 'Not returned' }}</dd></div>
                <div><dt>Broker fees</dt><dd>{{ ($breakdown['broker_known'] ?? false) ? money($breakdown['broker_pool']) : 'Not returned' }}</dd></div>
                <div><dt>Scheme adjustment</dt><dd>{{ $breakdown['scheme_label'] ?: 'None' }}</dd></div>
                <div><dt>Other pricing rules</dt><dd>{{ ($breakdown['rules'] ?? []) !== [] ? implode(', ', $breakdown['rules']) : 'None' }}</dd></div>
                <div><dt>Existing approved agent discount</dt><dd>{{ money($breakdown['existing_agent_discount'] ?? '0.00') }}</dd></div>
                <div><dt>Requested additional reduction</dt><dd>{{ money($breakdown['requested_reduction'] ?? $pending->adjustment_amount) }}</dd></div>
                <div><dt>Customer price before reduction</dt><dd>{{ money($breakdown['customer_before'] ?? $pending->existing_price) }}</dd></div>
                <div><dt>Proposed customer price</dt><dd>{{ money($breakdown['proposed'] ?? $pending->proposed_price) }}</dd></div>
                <div><dt>Estimated broker-funded shortfall</dt><dd>{{ money($breakdown['uncovered'] ?? '0.00') }}</dd></div>
            </dl>
            @if (($breakdown['margin_unknown'] ?? false) === true)
                <p class="sales-note">Margin unknown — Financial review required</p>
            @elseif (filled($breakdown['net_contribution'] ?? null))
                <p class="hint">Net brokerage contribution {{ money($breakdown['net_contribution']) }}. The insurer premium is unchanged.</p>
            @endif
            @if (($breakdown['path'] ?? '') === 'loss')
                <p class="sales-note">Loss-making sale — Additional approval required</p>
            @endif
        @endif
        @if (($breakdown['path'] ?? '') === 'loss')
            <form method="post" action="{{ route('quotations.discount-approvals.decide', [$quotation, $pending]) }}">
                @csrf
                <input type="hidden" name="decision" value="approved">
                <label>Commercial reason
                    <input name="notes" required minlength="10" maxlength="1000" data-plain>
                </label>
                <label class="studio-check"><input type="checkbox" name="confirm_loss" value="1" required> I confirm the brokerage-funded shortfall</label>
                <label class="studio-check"><input type="checkbox" name="confirm_remittance" value="1" required> The brokerage will still meet the insurer remittance and tax</label>
                @if (($breakdown['margin_unknown'] ?? false) === true)
                    <label class="studio-check"><input type="checkbox" name="acknowledge_review" value="1" required> I have reviewed this without a returned insurer remittance</label>
                @endif
                <button class="btn btn-primary" type="submit">Approve intentional brokerage loss</button>
            </form>
        @else
            <form method="post" action="{{ route('quotations.discount-approvals.decide', [$quotation, $pending]) }}">
                @csrf
                <input type="hidden" name="decision" value="approved">
                <label>Decision notes
                    <input name="notes" maxlength="1000" data-plain>
                </label>
                <button class="btn btn-primary" type="submit">Approve funded reduction</button>
            </form>
        @endif
        <form method="post" action="{{ route('quotations.discount-approvals.decide', [$quotation, $pending]) }}">
            @csrf
            <input type="hidden" name="decision" value="rejected">
            <button class="btn" type="submit">Reject adjustment</button>
        </form>
        <form method="post" action="{{ route('quotations.discount-approvals.decide', [$quotation, $pending]) }}">
            @csrf
            <input type="hidden" name="decision" value="amend">
            <button class="btn" type="submit">Request amendment</button>
        </form>
        @if (($breakdown['path'] ?? '') === 'loss' && $pending->status !== 'escalated')
            <form method="post" action="{{ route('quotations.discount-approvals.decide', [$quotation, $pending]) }}">
                @csrf
                <input type="hidden" name="decision" value="escalate">
                <button class="btn" type="submit">Escalate to director</button>
            </form>
        @endif
    @endif
@elseif (($shown['price']['fee_status'] ?? null) === 'rejected')
    <p class="sales-note">{{ $shown['price']['approval_message'] }}</p>
    @if (filled($shown['price']['proposed_price'] ?? null))
        <p class="hint">Proposed customer price {{ money($shown['price']['proposed_price']) }} was not approved. The customer price stays {{ money($shown['amount']) }}.</p>
    @endif
@endif
@if ($referrals->isNotEmpty())
    <details class="sales-actions">
        <summary>View referral</summary>
        @foreach ($referrals as $referral)
            <p>{{ $referral->reason }}</p>
            <p class="hint">Status: {{ str_replace('_', ' ', $referral->status) }}. Assigned to {{ $referral->assignee?->name ?? 'a manager' }}.</p>
            @foreach ($referral->events as $event)
                <p class="hint">{{ ucfirst(str_replace('_', ' ', $event->action)) }} {{ $event->user?->name }} {{ $event->created_at?->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</p>
            @endforeach
            @if ($openReferral && $openReferral->id === $referral->id && ($sales['can_decide'] ?? false) && $referral->requested_by !== auth()->id())
                <form method="post" action="{{ route('quotations.referrals.decide', [$quotation, $referral]) }}">
                    @csrf
                    <label>Decision
                        <select name="decision" data-plain>
                            <option value="approved">Approve within broker authority</option>
                            <option value="rejected">Reject</option>
                            <option value="more_information">Request more information</option>
                            <option value="referred_to_insurer">Refer to insurer</option>
                            <option value="awaiting_insurer">Await insurer decision</option>
                        </select>
                    </label>
                    <label>Notes
                        <input name="notes" required minlength="5" maxlength="2000" data-plain>
                    </label>
                    <button class="btn" type="submit">Record referral decision</button>
                </form>
            @endif
        @endforeach
    </details>
@endif
@if (($sales['can_request_review'] ?? false) && auth()->user()?->hasPermission('quotes.create') && $result->outcome?->value === 'quoted')
    <form method="post" action="{{ route('quotations.referrals.store', $quotation) }}" class="sales-actions">
        @csrf
        <input type="hidden" name="option" value="{{ $result->id }}">
        <label>Request underwriting review
            <select name="kind" data-plain>
                <option value="manual_confirmation">Manual insurer confirmation</option>
                <option value="documents">Additional documents</option>
                <option value="licensing">Licensing authority</option>
                <option value="age">Driver age</option>
                <option value="other">Other</option>
            </select>
        </label>
        <label>Reason
            <input name="reason" required minlength="10" maxlength="1000" data-plain>
        </label>
        <label>Evidence
            <input name="evidence" maxlength="2000" data-plain>
        </label>
        <button class="btn" type="submit">Request underwriting review</button>
    </form>
@endif
