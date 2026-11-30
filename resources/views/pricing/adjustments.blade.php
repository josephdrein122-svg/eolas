<section class="card studio-panel" aria-label="{{ $desk['label'] }} adjustments">
    <div class="studio-card-head">
        <div>
            <h2>{{ $desk['label'] }}</h2>
            <p>{{ $desk['intro'] }} A discount is kept on the quotation and sent to Open GI as a negative fee. The broker fee stays in Eòlas.</p>
        </div>
    </div>

    @forelse ($adjustmentRules as $rule)
        <article class="studio-adjust-card">
            <div>
                <strong>{{ $rule->name }}</strong>
                <p>{{ \App\Services\Pricing\PricingAdjustmentDesk::describe($rule) }}</p>
            </div>
            <div class="studio-adjust-meta">
                <span class="chip">{{ ucfirst($rule->status) }}</span>
                @if ($rule->scheme)
                    <span class="chip">{{ $rule->scheme->scheme_code }}</span>
                @else
                    <span class="chip">Any scheme</span>
                @endif
                @if ($rule->permitted_limit !== null)
                    <span class="chip">Maximum {{ money($rule->permitted_limit) }}</span>
                @endif
            </div>
            @if ($canManage)
                <div class="studio-actions">
                    @foreach (['active' => 'Activate', 'paused' => 'Pause', 'draft' => 'Make draft'] as $status => $label)
                        @if ($rule->status !== $status)
                            <form method="post" action="{{ route('pricing.rules.status', $rule) }}">
                                @csrf
                                <input type="hidden" name="desk" value="{{ $deskKey }}">
                                <input type="hidden" name="status" value="{{ $status }}">
                                <button class="btn btn-secondary" type="submit">{{ $label }}</button>
                            </form>
                        @endif
                    @endforeach
                </div>
            @endif
        </article>
    @empty
        <p class="studio-adjust-empty">No {{ strtolower($desk['label']) }} adjustment is stored yet.</p>
    @endforelse

    @if ($canManage)
        <details class="studio-live" open>
            <summary>Add a {{ strtolower($desk['label']) }} adjustment</summary>
            <form class="studio-fields" method="post" action="{{ route('pricing.rules.store') }}">
                @csrf
                <input type="hidden" name="desk" value="{{ $deskKey }}">
                <input type="hidden" name="rule_type" value="adjustment">
                <input type="hidden" name="audience" value="both">
                <input type="hidden" name="priority" value="100">
                <label>Name
                    <input name="name" required maxlength="160" value="{{ old('desk') === $deskKey ? old('name') : '' }}" placeholder="For example, Devon mid-premium">
                </label>
                <label>When
                    <select name="condition_field" data-plain>
                        @foreach ($desk['fields'] as $field)
                            <option value="{{ $field }}" @selected(old('condition_field') === $field)>{{ $adjustmentFields[$field]['label'] }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Comparison
                    <select name="condition_operator" data-plain>
                        @foreach ($adjustmentOperators as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Value
                    <input name="condition_value" required maxlength="120" list="pricing-places" value="{{ old('desk') === $deskKey ? old('condition_value') : '' }}" placeholder="1000, N1, Devon, yes">
                </label>
                <label>And
                    <input name="condition_value_to" maxlength="120" value="{{ old('desk') === $deskKey ? old('condition_value_to') : '' }}" placeholder="Upper end, if between">
                </label>
                @foreach ([0, 1] as $index)
                    <label>Also when
                        <select name="extra_conditions[{{ $index }}][field]" data-plain>
                            <option value="">No extra condition</option>
                            @foreach ($adjustmentFields as $field => $definition)
                                <option value="{{ $field }}">{{ $definition['label'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Comparison
                        <select name="extra_conditions[{{ $index }}][operator]" data-plain>
                            @foreach ($adjustmentOperators as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Value
                        <input name="extra_conditions[{{ $index }}][value]" maxlength="120" list="pricing-places" placeholder="Optional">
                    </label>
                    <label>And
                        <input name="extra_conditions[{{ $index }}][value_to]" maxlength="120" placeholder="Upper end">
                    </label>
                @endforeach
                <label>Then
                    <select name="action" data-plain>
                        <option value="discount">Discount</option>
                        <option value="increase">Increase</option>
                    </select>
                </label>
                <label>By
                    <select name="calculation_basis" data-plain>
                        <option value="percent">Percentage</option>
                        <option value="amount">Amount in pounds</option>
                    </select>
                </label>
                <label>Adjustment
                    <input name="adjustment_value" inputmode="decimal" required value="{{ old('desk') === $deskKey ? old('adjustment_value') : '' }}" placeholder="10 or 320.00">
                </label>
                <label>Maximum adjustment
                    <input name="permitted_limit" inputmode="decimal" value="{{ old('desk') === $deskKey ? old('permitted_limit') : '' }}">
                    <small>Required before this can be Active. A larger amount is not applied.</small>
                </label>
                <label>Funding
                    <select name="funding_source" data-plain>
                        <option value="commission">Commission</option>
                        <option value="broker_fee">Broker charge</option>
                    </select>
                </label>
                <label>Scheme
                    <select name="provider_scheme_id" data-plain>
                        <option value="">Any scheme</option>
                        @foreach ($ruleSchemes as $scheme)
                            <option value="{{ $scheme->id }}">{{ $scheme->insurer_name }} · {{ $scheme->scheme_code }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Status
                    <select name="status" data-plain>
                        <option value="draft">Draft</option>
                        <option value="active">Active</option>
                        <option value="paused">Paused</option>
                    </select>
                </label>
                <label>Product
                    <select name="product_code" data-plain>
                        <option value="">Any product</option>
                        @foreach ($products as $product)
                            <option value="{{ $product }}">{{ $product }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="btn btn-primary studio-save-btn" type="submit">Save adjustment</button>
            </form>
            <datalist id="pricing-places">
                @foreach ($places as $place)
                    <option value="{{ $place }}"></option>
                @endforeach
            </datalist>
        </details>
    @endif
</section>
