@php
    $current = $organisation ?? null;
    $editing = old('form') === $formKey;
    $selectedProducts = $editing ? old('product_ids', []) : ($current?->products->pluck('id')->all() ?? []);
    $methodValue = 'email';
    if ($current && $current->appetites->isNotEmpty()) {
        $methodValue = (string) ($current->appetites->first()->preferred_submission_method ?: 'email');
    }
    $value = fn (string $field, mixed $fallback = null): mixed => $editing ? old($field, $fallback) : ($fallback);
@endphp
<form method="post" action="{{ $action }}">
    @csrf
    @if ($current)
        @method('PUT')
    @endif
    <input type="hidden" name="form" value="{{ $formKey }}">
    <input type="hidden" name="return_tab" value="{{ $tab }}">
    <input type="hidden" name="return_q" value="{{ $filters['search'] }}">
    <input type="hidden" name="return_kind" value="{{ $filters['kind'] }}">
    <input type="hidden" name="return_insurer" value="{{ $filters['insurer'] }}">
    <input type="hidden" name="return_product" value="{{ $filters['product'] }}">
    <input type="hidden" name="return_status" value="{{ $filters['status'] }}">
    <input type="hidden" name="return_per_page" value="{{ request('per_page') }}">
    <header class="drawer-head">
        <h2>{{ $title }}</h2>
        <button class="btn" type="button" data-close>Close</button>
    </header>
    <div class="drawer-body">
        <h3>Organisation</h3>
        <div class="uw-fields">
            <div class="field"><label for="name-{{ $formKey }}">Organisation name</label><input id="name-{{ $formKey }}" name="name" value="{{ $value('name', $current?->name) }}" required maxlength="160"></div>
            <div class="field"><label for="kind-{{ $formKey }}">Kind</label>
                <select id="kind-{{ $formKey }}" name="kind" required>
                    @foreach (['insurer' => 'Insurer', 'mga' => 'MGA', 'other' => 'Other'] as $optionValue => $label)
                        <option value="{{ $optionValue }}" @selected($value('kind', $current?->kind) === $optionValue)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field is-wide"><label for="insurer-{{ $formKey }}">Linked insurer record</label>
                <select id="insurer-{{ $formKey }}" name="insurer_id">
                    <option value="">None</option>
                    @foreach ($insurerOptions as $option)
                        <option value="{{ $option['value'] }}" @selected((string) $value('insurer_id', $current?->insurer_id) === (string) $option['value'])>{{ $option['label'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field is-wide"><label for="products-{{ $formKey }}">Products</label>
                <select id="products-{{ $formKey }}" name="product_ids[]" multiple required>
                    @foreach ($products as $product)
                        <option value="{{ $product->id }}" @selected(in_array($product->id, $selectedProducts, true))>{{ $product->name }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <h3>How work is presented</h3>
        <div class="uw-fields">
            <div class="field"><label for="response-{{ $formKey }}">Typical response time</label><input id="response-{{ $formKey }}" name="typical_response_time" value="{{ $value('typical_response_time', $current?->typical_response_time) }}" maxlength="80"></div>
            <div class="field"><label for="presentation-{{ $formKey }}">Preferred presentation</label><input id="presentation-{{ $formKey }}" name="preferred_presentation" value="{{ $value('preferred_presentation', $current?->preferred_presentation) }}" maxlength="500"></div>
            <div class="field"><label for="method-{{ $formKey }}">Preferred submission method</label>
                <select id="method-{{ $formKey }}" name="preferred_submission_method">
                    @foreach (['email' => 'Email', 'portal' => 'Portal', 'telephone' => 'Telephone', 'post' => 'Post'] as $optionValue => $label)
                        <option value="{{ $optionValue }}" @selected($value('preferred_submission_method', $methodValue) === $optionValue)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field"><label for="status-{{ $formKey }}">Status</label>
                <select id="status-{{ $formKey }}" name="status" required>
                    <option value="active" @selected($value('status', $current?->status?->value ?? 'active') === 'active')>Active</option>
                    <option value="inactive" @selected($value('status', $current?->status?->value) === 'inactive')>Inactive</option>
                </select>
            </div>
        </div>
        <h3>Source</h3>
        <div class="uw-fields">
            <div class="field is-wide"><label for="source-{{ $formKey }}">Source of information</label><input id="source-{{ $formKey }}" name="information_source" value="{{ $value('information_source', $current?->information_source) }}" required maxlength="500"></div>
            <div class="field"><label for="confirmed-{{ $formKey }}">Last confirmed</label><input id="confirmed-{{ $formKey }}" type="date" name="information_confirmed_on" value="{{ $value('information_confirmed_on', $current?->information_confirmed_on?->toDateString()) }}"></div>
        </div>
        <h3>Appetite</h3>
        <div class="field"><label for="appetite-{{ $formKey }}">Risk appetite</label><textarea id="appetite-{{ $formKey }}" name="risk_appetite" rows="3">{{ $value('risk_appetite', $current?->risk_appetite) }}</textarea></div>
        <div class="uw-fields">
            <div class="field"><label for="occupations-{{ $formKey }}">Occupations considered</label><textarea id="occupations-{{ $formKey }}" name="occupations" rows="3">{{ $value('occupations', $current?->occupations) }}</textarea></div>
            <div class="field"><label for="vehicles-{{ $formKey }}">Vehicle categories</label><textarea id="vehicles-{{ $formKey }}" name="vehicle_categories" rows="3">{{ $value('vehicle_categories', $current?->vehicle_categories) }}</textarea></div>
            <div class="field"><label for="geography-{{ $formKey }}">Geographical restrictions</label><textarea id="geography-{{ $formKey }}" name="geographical_restrictions" rows="3">{{ $value('geographical_restrictions', $current?->geographical_restrictions) }}</textarea></div>
            <div class="field"><label for="referral-{{ $formKey }}">Referral conditions</label><textarea id="referral-{{ $formKey }}" name="referral_conditions" rows="3">{{ $value('referral_conditions', $current?->referral_conditions) }}</textarea></div>
            <div class="field is-wide"><label for="arrangements-{{ $formKey }}">Special arrangements</label><textarea id="arrangements-{{ $formKey }}" name="special_arrangements" rows="3">{{ $value('special_arrangements', $current?->special_arrangements) }}</textarea></div>
        </div>
        @if ($errors->any() && old('form') === $formKey)
            <div class="banner">{{ $errors->first() }}</div>
        @endif
        <p class="hint">Saving records this organisation for {{ $currentBrand->name ?? 'this broker' }}. No email is sent.</p>
    </div>
    <footer class="drawer-foot">
        <button class="btn" type="button" data-close>Cancel</button>
        <button class="btn btn-navy" type="submit">{{ $submit }}</button>
    </footer>
</form>
