@php
    $control = $control ?? $scheme->control;
    $status = ucfirst((string) $scheme->discovery_status);
@endphp
<div class="studio-fit">
    <form class="studio-control" id="scheme-form-{{ $scheme->id }}" method="post" action="{{ route('pricing.schemes.update', $scheme) }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="scheme_id" value="{{ $scheme->id }}">
        <div class="studio-flags">
            <label class="chip"><input type="hidden" name="active" value="0"><input type="checkbox" name="active" value="1" @checked($control->active)> Available in Eòlas</label>
            <label class="chip"><input type="hidden" name="new_business" value="0"><input type="checkbox" name="new_business" value="1" @checked($control->new_business)> New business</label>
            <label class="chip"><input type="hidden" name="renewals" value="0"><input type="checkbox" name="renewals" value="1" @checked($control->renewals)> Renewals</label>
            <label class="chip"><input type="hidden" name="agent_available" value="0"><input type="checkbox" name="agent_available" value="1" @checked($control->agent_available)> Agents</label>
            <label class="chip"><input type="hidden" name="customer_available" value="0"><input type="checkbox" name="customer_available" value="1" @checked($control->customer_available)> Customers</label>
            <label class="chip"><input type="hidden" name="referral_only" value="0"><input type="checkbox" name="referral_only" value="1" @checked($control->referral_only)> Referral only</label>
            <span class="chip">Catalogue</span>
            <span class="chip">{{ $status }}</span>
        </div>
        <div class="studio-fields">
            <label>Catalogue
                <select name="discovery_status" data-plain>
                    @foreach (['discovered' => 'Discovered', 'verified' => 'Verified', 'inactive' => 'Inactive'] as $value => $label)
                        <option value="{{ $value }}" @selected($scheme->discovery_status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>Adjustment
                <select name="adjustment_direction" data-plain>
                    @foreach (['none' => 'None', 'discount' => 'Discount', 'increase' => 'Increase'] as $value => $label)
                        <option value="{{ $value }}" @selected($control->adjustment_direction === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>By
                <select name="adjustment_basis" data-plain>
                    <option value="amount" @selected($control->adjustment_basis === 'amount')>Amount</option>
                    <option value="percent" @selected($control->adjustment_basis === 'percent')>Percentage</option>
                </select>
            </label>
            <label>Value <input name="adjustment_value" inputmode="decimal" value="{{ $control->adjustment_value }}"></label>
            <label>Funding
                <select name="funding_source" data-plain>
                    <option value="">Not set</option>
                    <option value="commission" @selected($control->funding_source === 'commission')>Commission</option>
                    <option value="broker_fee" @selected($control->funding_source === 'broker_fee')>Broker charge</option>
                </select>
            </label>
            <label>Maximum adjustment
                <input name="permitted_limit" inputmode="decimal" value="{{ $control->permitted_limit }}" aria-describedby="permitted-limit-{{ $scheme->id }}">
                <small id="permitted-limit-{{ $scheme->id }}">The largest amount this adjustment may change the customer price. A draft can be saved without it. Active requires it, and a larger amount is not applied.</small>
            </label>
            <label>Authorisation
                <select name="adjustment_status" data-plain>
                    @foreach (['draft' => 'Draft', 'active' => 'Active', 'paused' => 'Paused'] as $value => $label)
                        <option value="{{ $value }}" @selected(($control->adjustment_status ?? 'draft') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>From <input type="date" name="effective_from" data-plain value="{{ $control->effective_from?->toDateString() }}"></label>
            <label>Until <input type="date" name="effective_until" data-plain value="{{ $control->effective_until?->toDateString() }}"></label>
        </div>
        <div class="studio-save">
            <input name="notes" value="{{ $control->notes }}" maxlength="1000" placeholder="Note">
            <button class="btn btn-primary studio-save-btn" type="submit">Save scheme</button>
        </div>
    </form>
    @php $preview = app(\App\Services\Commercial\QuotedCustomerPrice::class)->preview($control); @endphp
    @if ($control->adjustment_direction !== 'none')
        <p class="studio-preview">Preview, not a quotation. Insurer price £1,200.00. Adjustment {{ $preview['example_label'] ?? 'none' }}. Final customer price {{ money((string) ($preview['example_total'] ?? '1200.00')) }}. Funding {{ $control->funding_source === 'commission' ? 'commission sacrifice' : ($control->funding_source === 'broker_fee' ? 'broker charge' : 'not recorded') }}@if ($control->permitted_limit !== null), permitted limit {{ money((string) $control->permitted_limit) }}@endif. Status: {{ $control->displayStatus() }}.@if (filled($preview['issue'] ?? null)) {{ $preview['issue'] }}@endif</p>
    @endif
</div>
