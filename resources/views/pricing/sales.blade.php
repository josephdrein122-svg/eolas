<section class="card studio-panel" aria-label="Sales controls">
    <div class="studio-card-head">
        <div>
            <h2>Sales controls</h2>
            <p>Permissions for {{ $currentBrand->name }}. An individual agent record replaces the role, team, and brand record.</p>
        </div>
    </div>
    @if ($canManage)
        <form method="post" action="{{ route('pricing.sales.store') }}" class="studio-fields">
            @csrf
            <label>Applies to
                <select name="scope" data-plain>
                    <option value="role">Role</option>
                    <option value="team">Team</option>
                    <option value="user">Individual agent</option>
                    <option value="brand">Brand default</option>
                </select>
            </label>
            <label>Role
                <select name="role_id" data-plain>
                    <option value="">Choose a role</option>
                    @foreach ($authorityRoles as $role)
                        <option value="{{ $role->id }}">{{ $role->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>Team
                <select name="team_id" data-plain>
                    <option value="">Choose a team</option>
                    @foreach ($authorityTeams as $team)
                        <option value="{{ $team->id }}">{{ $team->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>Agent
                <select name="user_id" data-plain>
                    <option value="">Choose an agent</option>
                    @foreach ($authorityUsers as $agent)
                        <option value="{{ $agent->id }}">{{ $agent->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>Products they can sell
                <input name="product_codes" value="{{ old('product_codes') }}" placeholder="taxi, private_car" data-plain>
            </label>
            <label>Maximum fixed discount
                <input name="max_fixed_discount" type="number" min="0" step="0.01" value="{{ old('max_fixed_discount', '0') }}" data-plain>
            </label>
            <label>Maximum percentage discount
                <input name="max_percent_discount" type="number" min="0" max="100" step="0.01" value="{{ old('max_percent_discount', '0') }}" data-plain>
            </label>
            <label>Maximum broker fee waiver
                <input name="max_fee_waiver" type="number" min="0" step="0.01" value="{{ old('max_fee_waiver', '0') }}" data-plain>
            </label>
            <label>Maximum price increase
                <input name="max_price_increase" type="number" min="0" step="0.01" value="{{ old('max_price_increase', '0') }}" data-plain>
            </label>
            <label class="studio-check"><input type="checkbox" name="manual_quotes" value="1"> Manual insurer quotes</label>
            <label class="studio-check"><input type="checkbox" name="amend_broker_fees" value="1"> Amend broker fees</label>
            <label class="studio-check"><input type="checkbox" name="request_overrides" value="1"> Request underwriting overrides</label>
            <label class="studio-check"><input type="checkbox" name="approve_referrals" value="1"> Approve referrals</label>
            <label class="studio-check"><input type="checkbox" name="activate_pricing_rules" value="1"> Activate pricing rules</label>
            <label class="studio-check"><input type="checkbox" name="view_commission" value="1"> View commission</label>
            <label class="studio-check"><input type="checkbox" name="authorise_quotes" value="1"> Authorise customer quotations</label>
            <div class="studio-save">
                <button class="btn btn-primary studio-save-btn" type="submit">Save sales authority</button>
            </div>
        </form>
    @else
        <p>You can view sales controls. Only a brokerage manager can change them.</p>
    @endif
    <div class="table-wrap">
        <table class="studio-table">
            <thead>
                <tr>
                    <th>Applies to</th>
                    <th>Fixed discount</th>
                    <th>Percent</th>
                    <th>Fee waiver</th>
                    <th>Increase</th>
                    <th>Quotes</th>
                    <th>Referrals</th>
                    <th>Commission</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($authorities as $authority)
                    <tr>
                        <td>{{ $authority->label() }}</td>
                        <td>{{ money($authority->max_fixed_discount) }}</td>
                        <td>{{ $authority->max_percent_discount }}%</td>
                        <td>{{ money($authority->max_fee_waiver) }}</td>
                        <td>{{ money($authority->max_price_increase) }}</td>
                        <td>{{ $authority->authorise_quotes ? 'Yes' : 'No' }}</td>
                        <td>{{ $authority->approve_referrals ? 'Yes' : 'No' }}</td>
                        <td>{{ $authority->view_commission ? 'Yes' : 'No' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8">No sales authority has been saved. Agents have no discount authority until a manager sets one.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="studio-card-head">
        <div>
            <h2>Intentional loss-making sales</h2>
            <p>A manager must turn this on for {{ $currentBrand->name }}. Manager access alone does not permit a loss.</p>
        </div>
    </div>
    @if ($canManage)
        <form method="post" action="{{ route('pricing.loss-policy.update') }}" class="studio-fields">
            @csrf
            <label class="studio-check"><input type="checkbox" name="permitted" value="1" @checked(old('permitted', $lossPolicy?->permitted))> Permit intentional loss-making sales</label>
            <label>Maximum loss a manager may approve
                <input name="manager_limit" type="number" min="0" step="0.01" value="{{ old('manager_limit', $lossPolicy?->manager_limit) }}" data-plain>
            </label>
            <label>Maximum loss a director may approve
                <input name="director_limit" type="number" min="0" step="0.01" value="{{ old('director_limit', $lossPolicy?->director_limit) }}" data-plain>
            </label>
            <label>Director approval above
                <input name="director_required_above" type="number" min="0" step="0.01" value="{{ old('director_required_above', $lossPolicy?->director_required_above) }}" data-plain>
            </label>
            <label>Monthly loss budget
                <input name="monthly_budget" type="number" min="0" step="0.01" value="{{ old('monthly_budget', $lossPolicy?->monthly_budget) }}" data-plain>
            </label>
            <label>Products that prohibit a loss
                <input name="prohibited_products" value="{{ old('prohibited_products', implode(', ', $lossPolicy?->prohibited_products ?? [])) }}" placeholder="private_car" data-plain>
            </label>
            <label>Schemes that prohibit a loss
                <input name="prohibited_schemes" value="{{ old('prohibited_schemes', implode(', ', $lossPolicy?->prohibited_schemes ?? [])) }}" placeholder="EFCN" data-plain>
            </label>
            <label class="studio-check"><input type="checkbox" name="reason_required" value="1" @checked(old('reason_required', $lossPolicy?->reason_required ?? true))> Commercial reason required</label>
            <label class="studio-check"><input type="checkbox" name="finance_approval_required" value="1" @checked(old('finance_approval_required', $lossPolicy?->finance_approval_required))> Additional finance approval required</label>
            <div class="studio-save">
                <button class="btn btn-primary studio-save-btn" type="submit">Save loss rules</button>
            </div>
        </form>
    @endif
    @if (is_array($lossReport))
        <p>This month: {{ $lossReport['count'] }} authorised {{ $lossReport['count'] === 1 ? 'loss' : 'losses' }}, {{ money($lossReport['total']) }}@if ($lossReport['budget']) of a {{ money($lossReport['budget']) }} budget @endif.</p>
        @foreach ($lossReport['by_manager'] as $name => $amount)
            <p class="hint">{{ $name }} authorised {{ money($amount) }}</p>
        @endforeach
        @foreach ($lossReport['by_product'] as $name => $amount)
            <p class="hint">{{ $name }}: {{ money($amount) }}</p>
        @endforeach
        @foreach ($lossReport['by_scheme'] as $name => $amount)
            <p class="hint">{{ $name }}: {{ money($amount) }}</p>
        @endforeach
    @endif
</section>
