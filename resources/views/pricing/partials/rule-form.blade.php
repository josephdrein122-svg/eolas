<form class="studio-fields" method="post" action="{{ $rule ? route('pricing.rules.update', $rule) : route('pricing.rules.store') }}">
    @csrf
    @if ($rule)
        @method('PUT')
    @endif
    <label>Name <input name="name" required maxlength="160" value="{{ old('name', $rule?->name ?? '') }}"></label>
    <label>Type
        <select name="rule_type" data-plain>
            @foreach (['postcode_discount' => 'Postcode discount', 'age_band' => 'Age-band pricing', 'premium_band' => 'Premium band', 'licensing_referral' => 'Licensing authority referral', 'scheme_exclusion' => 'Scheme exclusion'] as $value => $label)
                <option value="{{ $value }}" @selected(old('rule_type', $rule?->rule_type ?? 'postcode_discount') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label>Product
        <select name="product_code" data-plain>
            <option value="">Any product</option>
            @foreach ($products as $product)
                <option value="{{ $product }}" @selected(old('product_code', $rule?->product_code ?? '') === $product)>{{ $product }}</option>
            @endforeach
        </select>
    </label>
    <label>Scheme
        <input class="studio-search" type="search" placeholder="Find a scheme" data-rule-scheme-filter aria-label="Find a scheme">
        <select name="provider_scheme_id" data-plain>
            <option value="">Any scheme</option>
            @foreach ($ruleSchemes as $scheme)
                <option value="{{ $scheme->id }}" @selected(old('provider_scheme_id', $rule?->provider_scheme_id ?? '') === $scheme->id)>{{ $scheme->insurer_name }} · {{ $scheme->scheme_code }}</option>
            @endforeach
        </select>
    </label>
    <label>Condition
        <select name="condition_field" data-plain>
            @foreach (['postcode_district' => 'Postcode district', 'driver_age' => 'Driver age', 'annual_premium' => 'Annual premium', 'licensing_authority' => 'Taxi licensing authority', 'vehicle_age' => 'Vehicle age'] as $value => $label)
                <option value="{{ $value }}" @selected(old('condition_field', $rule?->condition_field ?? 'postcode_district') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label>Operator
        <select name="condition_operator" data-plain>
            @foreach (['eq' => 'Equals', 'between' => 'Between', 'gt' => 'Greater than', 'gte' => 'At least', 'lt' => 'Less than', 'lte' => 'At most'] as $value => $label)
                <option value="{{ $value }}" @selected(old('condition_operator', $rule?->condition_operator ?? 'eq') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label>Value <input name="condition_value" required value="{{ old('condition_value', $rule?->condition_value ?? '') }}"></label>
    <label>To <input name="condition_value_to" value="{{ old('condition_value_to', $rule?->condition_value_to ?? '') }}"></label>
    <label>Action
        <select name="action" data-plain>
            @foreach (['discount' => 'Discount', 'increase' => 'Increase', 'refer' => 'Require referral', 'exclude' => 'Exclude scheme'] as $value => $label)
                <option value="{{ $value }}" @selected(old('action', $rule?->action ?? 'discount') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label>By
        <select name="calculation_basis" data-plain>
            <option value="">Not a price change</option>
            <option value="amount" @selected(old('calculation_basis', $rule?->calculation_basis ?? '') === 'amount')>Amount</option>
            <option value="percent" @selected(old('calculation_basis', $rule?->calculation_basis ?? '') === 'percent')>Percentage</option>
        </select>
    </label>
    <label>Adjustment <input name="adjustment_value" inputmode="decimal" value="{{ old('adjustment_value', $rule?->adjustment_value ?? '') }}"></label>
    <label>Funding
        <select name="funding_source" data-plain>
            <option value="">Not set</option>
            <option value="commission" @selected(old('funding_source', $rule?->funding_source ?? '') === 'commission')>Insurer discount (commission)</option>
            <option value="broker_fee" @selected(old('funding_source', $rule?->funding_source ?? '') === 'broker_fee')>Broker fee</option>
        </select>
    </label>
    <label>Maximum adjustment
        <input name="permitted_limit" inputmode="decimal" value="{{ old('permitted_limit', $rule?->permitted_limit ?? '') }}">
        <small>The largest amount this rule may change the customer price. Required before the rule can be Active. A larger amount is not applied.</small>
    </label>
    <label>Priority <input name="priority" inputmode="numeric" required value="{{ old('priority', $rule?->priority ?? 100) }}"></label>
    <label>Audience
        <select name="audience" data-plain>
            @foreach (['both' => 'Agent and customer', 'agent' => 'Agent only', 'customer' => 'Customer only'] as $value => $label)
                <option value="{{ $value }}" @selected(old('audience', $rule?->audience ?? 'both') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label>Status
        <select name="status" data-plain>
            @foreach (['draft' => 'Draft', 'active' => 'Active', 'paused' => 'Paused'] as $value => $label)
                <option value="{{ $value }}" @selected(old('status', $rule?->status ?? 'draft') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label>From <input type="date" name="effective_from" data-plain value="{{ old('effective_from', $rule?->effective_from?->toDateString()) }}"></label>
    <label>Until <input type="date" name="effective_until" data-plain value="{{ old('effective_until', $rule?->effective_until?->toDateString()) }}"></label>
    <label>Rationale <input name="rationale" maxlength="2000" value="{{ old('rationale', $rule?->rationale ?? '') }}"></label>
    <button class="btn btn-primary studio-save-btn" type="submit">{{ $rule ? 'Save rule' : 'Create rule' }}</button>
</form>
<script>
    document.querySelectorAll('[data-rule-scheme-filter]').forEach((input) => {
        const select = input.parentElement?.querySelector('select');
        if (!(select instanceof HTMLSelectElement)) {
            return;
        }
        input.addEventListener('input', () => {
            const query = input.value.trim().toLowerCase();
            [...select.options].forEach((option) => {
                option.hidden = query !== '' && option.value !== '' && !option.text.toLowerCase().includes(query);
            });
        });
    });
</script>
