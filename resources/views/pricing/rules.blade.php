<section class="card studio-panel" aria-label="Pricing rules">
    <div class="studio-card-head">
        <div>
            <h2>Pricing rules</h2>
            <p>Rules stay drafts until they are authorised. A draft does not change a stored quotation or an insurer premium.</p>
        </div>
    </div>

    @if ($canManage)
        <form class="studio-filters" method="post" action="{{ route('pricing.rules.test') }}">
            @csrf
            <select name="quotation_id" required data-plain aria-label="Stored quotation">
                <option value="">Test against a stored quotation</option>
                @foreach ($ruleQuotations as $quotation)
                    <option value="{{ $quotation->id }}">{{ $quotation->reference }}</option>
                @endforeach
            </select>
            <select name="rule_id" data-plain aria-label="Rule">
                <option value="">All rules</option>
                @foreach ($rules as $rule)
                    <option value="{{ $rule->id }}">{{ $rule->name }}</option>
                @endforeach
            </select>
            <button class="btn btn-secondary" type="submit">Test rule</button>
        </form>
    @endif

    @if (is_array(session('rule_test')))
        <div class="table-wrap">
            <p>Test of {{ session('rule_test.reference') }}. Postcode district {{ session('rule_test.facts.postcode_district') ?? 'not recorded' }}, driver age {{ session('rule_test.facts.driver_age') ?? 'not recorded' }}, licensing authority {{ session('rule_test.facts.licensing_authority') ?? 'not recorded' }}, vehicle age {{ session('rule_test.facts.vehicle_age') ?? 'not recorded' }}.</p>
            <table class="studio-table">
                <thead>
                    <tr>
                        <th>Rule</th>
                        <th>Condition</th>
                        <th>Original customer price</th>
                        <th>Proposed adjustment</th>
                        <th>Final customer price</th>
                        <th>Referral or exclusion</th>
                        <th>Authorised</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse (session('rule_test.rows') as $row)
                        <tr>
                            <td>{{ $row['rule'] }} · {{ $row['scheme'] }}</td>
                            <td>{{ $row['condition'] }}</td>
                            <td>{{ money($row['original']) }}</td>
                            <td>{{ $row['proposed_adjustment'] ? money($row['proposed_adjustment']) : 'None' }}</td>
                            <td>{{ money($row['final_if_authorised']) }}</td>
                            <td>{{ $row['exclusion'] ?? $row['referral'] ?? 'None' }}</td>
                            <td>{{ $row['authorised'] ? 'Authorised' : 'Not authorised' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7">This quotation has no stored offer to test.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endif

    @if ($canManage)
        <details open>
            <summary>Create a rule</summary>
            @include('pricing.partials.rule-form', ['rule' => null])
        </details>
    @endif

    @forelse ($rules as $rule)
        <article class="studio-history-item">
            <div>
                <strong>{{ $rule->name }}</strong>
                <span class="chip">{{ $rule->typeLabel() }}</span>
                <span class="chip">{{ ucfirst($rule->status) }}</span>
                <span class="chip">Priority {{ $rule->priority }}</span>
                @if ($rule->scheme)
                    <span class="chip">{{ $rule->scheme->scheme_code }}</span>
                @endif
            </div>
            @if ($canManage)
                <div class="studio-actions">
                    <form method="post" action="{{ route('pricing.rules.duplicate', $rule) }}">@csrf<button class="btn btn-secondary" type="submit">Duplicate</button></form>
                    @foreach (['active' => 'Activate', 'paused' => 'Pause', 'draft' => 'Make draft'] as $status => $label)
                        @if ($rule->status !== $status)
                            <form method="post" action="{{ route('pricing.rules.status', $rule) }}">@csrf<input type="hidden" name="status" value="{{ $status }}"><button class="btn btn-secondary" type="submit">{{ $label }}</button></form>
                        @endif
                    @endforeach
                </div>
            @endif
        </article>
        @if ($canManage)
            <details>
                <summary>Edit {{ $rule->name }}</summary>
                @include('pricing.partials.rule-form', ['rule' => $rule])
            </details>
        @endif
        @foreach ($rule->audits->sortByDesc('created_at')->take(8) as $audit)
            <p class="studio-source">{{ $audit->summary }} {{ uk_datetime($audit->created_at) }}</p>
        @endforeach
    @empty
        <p>No pricing rules are stored for this brand.</p>
    @endforelse
</section>
