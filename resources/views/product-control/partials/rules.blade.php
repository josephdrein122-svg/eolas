@php
    $grouped = $rules->filter(function ($rule) use ($group): bool {
        $kindGroup = \App\Services\Commercial\RuleCatalogue::definition($rule->kind)['group'];

        return $group === 'pricing' ? in_array($kindGroup, ['fee', 'discount'], true) : $kindGroup === $group;
    });
    $kindOptions = array_filter(\App\Enums\RuleKind::cases(), function ($kind) use ($group): bool {
        $kindGroup = \App\Services\Commercial\RuleCatalogue::definition($kind)['group'];

        return $group === 'pricing' ? in_array($kindGroup, ['fee', 'discount'], true) : $kindGroup === $group;
    });
@endphp
<section class="card card-pad">
    <div class="ops-card-head">
        <div>
            <h2>{{ $heading }}</h2>
            <p>{{ $intro }}</p>
        </div>
        @if (auth()->user()->hasPermission('commercial_rules.draft') && $kindOptions !== [])
            <button class="btn" type="button" data-open="rule-modal-{{ $group }}">New rule</button>
        @endif
    </div>
    <div class="rule-list">
        @forelse ($grouped as $rule)
            <article>
                <h3>{{ $rule->name }} <span class="muted">v{{ $rule->version }}</span></h3>
                <p>{{ $rule->kind->label() }} · {{ $rule->authority->label() }} · {{ $rule->status->label() }} · {{ $rule->scheme?->name ?? ($rule->product_id ? 'This product' : 'All products in this brand') }}</p>
                <p class="muted">
                    @if ($rule->applies_to_quote)
                        Local amount only. The insurer premium is not changed.
                    @else
                        Recorded for preview. It is not deducted from an NVT premium.
                    @endif
                    @if ($rule->effective_from || $rule->effective_until)
                        {{ $rule->effective_from ? uk_date($rule->effective_from) : 'Open start' }} to {{ $rule->effective_until ? uk_date($rule->effective_until) : 'open end' }}.
                    @endif
                </p>
                @if ($rule->status->value === 'draft' && auth()->user()->hasPermission('commercial_rules.validate'))
                    <form method="post" action="{{ route('commercial-rules.validate', $rule) }}">@csrf<button class="btn" type="submit">Validate</button></form>
                @endif
                @if ($rule->status->value === 'validated' && auth()->user()->hasPermission('commercial_rules.draft'))
                    <form method="post" action="{{ route('commercial-rules.submit', $rule) }}">@csrf<button class="btn" type="submit">Submit</button></form>
                @endif
                @if ($rule->status->value === 'pending_approval' && auth()->user()->hasPermission('commercial_rules.approve') && $rule->created_by !== auth()->id())
                    <form method="post" action="{{ route('commercial-rules.approve', $rule) }}">@csrf<button class="btn" type="submit">Approve</button></form>
                @endif
                @if ($rule->needs_compliance && $rule->compliance_approved_at === null && in_array($rule->status->value, ['pending_approval', 'approved'], true) && auth()->user()->hasPermission('commercial_rules.compliance') && $rule->created_by !== auth()->id())
                    <form method="post" action="{{ route('commercial-rules.compliance', $rule) }}">@csrf<button class="btn" type="submit">Compliance approval</button></form>
                @endif
                @if ($rule->status->value === 'approved' && auth()->user()->hasPermission('commercial_rules.publish') && $rule->created_by !== auth()->id())
                    <form method="post" action="{{ route('commercial-rules.publish', $rule) }}">@csrf<button class="btn btn-primary" type="submit">Publish</button></form>
                @endif
            </article>
        @empty
            <p class="muted">No {{ strtolower($heading) }} have been recorded.</p>
        @endforelse
    </div>
</section>
@if (auth()->user()->hasPermission('commercial_rules.draft') && $kindOptions !== [])
    <div class="modal" id="rule-modal-{{ $group }}">
        <div class="modal-backdrop" data-close></div>
        <div class="modal-card modal-wide" role="dialog" aria-modal="true" aria-labelledby="rule-title-{{ $group }}">
            <div class="ops-card-head">
                <h2 id="rule-title-{{ $group }}">Draft a rule</h2>
                <button class="btn" type="button" data-close>Close</button>
            </div>
            <form method="post" action="{{ route('product-control.rules.store', $product) }}">
                @csrf
                <div class="form-grid">
                    <div class="field"><label for="kind-{{ $group }}">Type</label>
                        <select id="kind-{{ $group }}" name="kind">@foreach ($kindOptions as $kind)<option value="{{ $kind->value }}">{{ $kind->label() }}</option>@endforeach</select>
                    </div>
                    <div class="field"><label for="name-{{ $group }}">Name</label><input id="name-{{ $group }}" name="name" required maxlength="160"></div>
                    <div class="field"><label for="value-{{ $group }}">Value</label><input id="value-{{ $group }}" name="value" inputmode="decimal"></div>
                    <div class="field"><label for="maximum-{{ $group }}">Maximum amount</label><input id="maximum-{{ $group }}" name="maximum_amount" inputmode="decimal"></div>
                    @if ($group === 'pricing')
                        <div class="field"><label for="basis-{{ $group }}">Promotion basis</label>
                            <select id="basis-{{ $group }}" name="calculation_basis"><option value="fixed">Fixed amount</option><option value="percentage">Percentage</option></select>
                        </div>
                    @endif
                    @if ($group === 'postcode')
                        <div class="field"><label for="scope-{{ $group }}">Postcode scope</label>
                            <select id="scope-{{ $group }}" name="postcode_scope"><option value="full">Full postcode</option><option value="outward">Outward code</option><option value="district">District</option><option value="area">Area</option><option value="zone">Zone</option></select>
                        </div>
                        <div class="field"><label for="pattern-{{ $group }}">Pattern</label><input id="pattern-{{ $group }}" name="postcode_pattern" maxlength="80"></div>
                    @endif
                    @if ($group === 'eligibility')
                        <div class="field"><label for="operator-{{ $group }}">Operator</label>
                            <select id="operator-{{ $group }}" name="eligibility_operator"><option value="gt">Greater than</option><option value="gte">At least</option><option value="lt">Less than</option><option value="lte">At most</option><option value="eq">Equal to</option><option value="between">Between</option></select>
                        </div>
                        <div class="field"><label for="eligibility-{{ $group }}">Value</label><input id="eligibility-{{ $group }}" name="eligibility_value"></div>
                        <div class="field"><label for="eligibility-to-{{ $group }}">And</label><input id="eligibility-to-{{ $group }}" name="eligibility_value_to"></div>
                    @endif
                    <div class="field"><label for="outcome-{{ $group }}">Outcome</label>
                        <select id="outcome-{{ $group }}" name="outcome"><option value="">Not an eligibility rule</option><option value="eligible">Eligible</option><option value="refer">Refer</option><option value="excluded">Excluded</option><option value="enabled">Enabled</option><option value="suspended">Suspended</option></select>
                    </div>
                    <div class="field"><label for="insurer-{{ $group }}">Insurer</label>
                        <select id="insurer-{{ $group }}" name="insurer_id"><option value="">Any insurer</option>@foreach ($schemes->unique('insurer_id') as $scheme)<option value="{{ $scheme->insurer_id }}">{{ $scheme->insurer->name }}</option>@endforeach</select>
                    </div>
                    <div class="field"><label for="scheme-{{ $group }}">Scheme</label>
                        <select id="scheme-{{ $group }}" name="scheme_id"><option value="">Any scheme</option>@foreach ($schemes as $scheme)<option value="{{ $scheme->id }}">{{ $scheme->name }}</option>@endforeach</select>
                    </div>
                    <div class="field"><label for="channel-{{ $group }}">Channel</label>
                        <select id="channel-{{ $group }}" name="channel"><option value="">Any channel</option><option value="direct">Direct</option><option value="telephone">Telephone</option><option value="aggregator">Aggregator</option><option value="broker">Broker</option></select>
                    </div>
                    <div class="field"><label for="transaction-{{ $group }}">Transaction</label>
                        <select id="transaction-{{ $group }}" name="transaction_type"><option value="">Any transaction</option><option value="new_business">New business</option><option value="renewal">Renewal</option><option value="mta">Mid-term adjustment</option></select>
                    </div>
                    <div class="field"><label for="risk-{{ $group }}">Risk category</label>
                        <select id="risk-{{ $group }}" name="risk_category"><option value="">Any approved category</option><option value="standard">Standard</option><option value="fleet">Fleet</option><option value="high_value">High value</option><option value="young_driver">Young driver</option></select>
                    </div>
                    <div class="field"><label for="from-{{ $group }}">Effective from</label><input id="from-{{ $group }}" type="date" name="effective_from"></div>
                    <div class="field"><label for="until-{{ $group }}">Effective until</label><input id="until-{{ $group }}" type="date" name="effective_until"></div>
                </div>
                <div class="field"><label for="evidence-{{ $group }}">Approval evidence</label><input id="evidence-{{ $group }}" name="approval_evidence" maxlength="1000"></div>
                <div class="field"><label for="authority-{{ $group }}">Insurer authority evidence</label><input id="authority-{{ $group }}" name="authority_evidence" maxlength="1000"></div>
                <div class="field"><label for="reason-{{ $group }}">Reason</label><input id="reason-{{ $group }}" name="reason" maxlength="500"></div>
                <label class="checkline"><input type="checkbox" name="brand_wide" value="1"> Apply to every product in this brand</label>
                <button class="btn btn-primary" type="submit">Save draft</button>
            </form>
        </div>
    </div>
@endif
