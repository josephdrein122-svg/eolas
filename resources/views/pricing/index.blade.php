@extends('layouts.app')
@section('content')
    <div class="studio-desk">
        <header class="page-header">
            <div>
                <h1>Pricing Studio <x-info-tip>Scheme controls belong to the selected brand. A local switch does not change NVT or Open GI.</x-info-tip></h1>
                <p>Insurer and scheme catalogue for <strong>{{ $currentBrand->name }}</strong>.</p>
            </div>
            @if ($canManage)
                <form method="post" action="{{ route('pricing.sync') }}">
                    @csrf
                    <button class="btn btn-primary studio-sync" type="submit">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg>
                        Sync insurers &amp; schemes
                    </button>
                </form>
            @endif
        </header>

        <nav class="studio-tabs" aria-label="Pricing Studio sections">
            <a href="{{ route('pricing.index') }}#studio-overview" @class(['is-current' => $section === 'catalogue'])>Overview</a>
            <a href="{{ route('pricing.index') }}#studio-schemes">Insurers &amp; schemes</a>
            <a href="{{ route('pricing.index', ['section' => 'rules']) }}" @class(['is-current' => $section === 'rules'])>Pricing rules</a>
            <a href="{{ route('pricing.index', ['section' => 'premium']) }}" @class(['is-current' => $section === 'premium'])>Premium</a>
            <a href="{{ route('pricing.index', ['section' => 'location']) }}" @class(['is-current' => $section === 'location'])>Location</a>
            <a href="{{ route('pricing.index', ['section' => 'driver']) }}" @class(['is-current' => $section === 'driver'])>Driver</a>
            <a href="{{ route('pricing.index', ['section' => 'history']) }}" @class(['is-current' => $section === 'history'])>History</a>
            <a href="{{ route('pricing.index', ['section' => 'vehicle']) }}" @class(['is-current' => $section === 'vehicle'])>Vehicle</a>
            <a href="{{ route('pricing.index', ['section' => 'sales']) }}" @class(['is-current' => $section === 'sales'])>Sales controls</a>
            <a href="{{ route('pricing.index', ['section' => 'referrals']) }}" @class(['is-current' => $section === 'referrals'])>Referrals</a>
            <span>Rule simulator</span>
            <span>Performance</span>
            <a href="{{ route('pricing.index') }}#studio-audit">Audit</a>
        </nav>

        @if ($section === 'rules')
            @include('pricing.rules')
        @elseif (is_array($desk))
            @include('pricing.adjustments')
        @elseif ($section === 'sales')
            @include('pricing.sales')
        @elseif ($section === 'referrals')
            @include('pricing.referrals')
        @else
        <section class="card studio-panel" id="studio-overview" aria-label="Catalogue overview">
            <div class="studio-card-head">
                <div>
                    <h2>Overview</h2>
                    <p>These counts come from the stored catalogue. Conversion, premium and commission are not shown because this stage does not calculate them.</p>
                </div>
                <span class="chip"><span class="dot dot-green"></span>Stored catalogue</span>
            </div>
            <div class="studio-counts">
                <div><span>Discovered schemes <i class="dot dot-blue"></i></span><strong>{{ $counts['schemes'] }}</strong></div>
                <div><span>Locally available <i class="dot dot-green"></i></span><strong>{{ $counts['active'] }}</strong></div>
                <div><span>Saved adjustments <i class="dot dot-slate"></i></span><strong>{{ $counts['adjustments'] }}</strong></div>
                <div><span>Results in the last scan <i class="dot dot-amber"></i></span><strong>{{ $sync?->scanned_results ?? 0 }}</strong></div>
            </div>
            <div class="studio-sources">
                <p><strong>NVT.</strong> {{ $sources['nvt']['note'] }}</p>
                <p><strong>Open GI.</strong> {{ $sources['open_gi']['note'] }}</p>
                <p><strong>Direct.</strong> {{ $sources['direct']['note'] }}</p>
            </div>
            <p class="studio-sync-note">
                @if ($sync)
                    Last sync {{ uk_datetime($sync->created_at) }} by {{ $sync->user?->name ?? 'Eòlas' }}. {{ $sync->new_count }} new, {{ $sync->changed_count }} changed, {{ $sync->unchanged_count }} unchanged. None were removed.
                @else
                    No sync has been run for this brand.
                @endif
            </p>
            <details class="studio-live" open>
                <summary>
                    Active adjustments
                    <span class="chip">{{ $activeAdjustments->count() + $activeRules->count() }}</span>
                </summary>
                @if ($activeAdjustments->isEmpty() && $activeRules->isEmpty())
                    <p>No adjustment is live for this brand. A saved draft stays off until it is set to Active, funded, and given a maximum adjustment.</p>
                @else
                    <div class="table-wrap">
                        <table class="studio-table">
                            <thead>
                                <tr>
                                    <th>Where</th>
                                    <th>Adjustment</th>
                                    <th>Change</th>
                                    <th>Funding</th>
                                    <th>Maximum</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($activeAdjustments as $scheme)
                                    @php $control = $scheme->control; @endphp
                                    <tr>
                                        <td>Scheme</td>
                                        <td><strong>{{ $scheme->insurer_name ?: 'Not named' }}</strong> · {{ $scheme->scheme_code }}</td>
                                        <td>
                                            {{ ucfirst((string) $control->adjustment_direction) }}
                                            @if ($control->adjustment_basis === 'percent')
                                                {{ rtrim(rtrim((string) $control->adjustment_value, '0'), '.') }}%
                                            @else
                                                {{ money((string) $control->adjustment_value) }}
                                            @endif
                                        </td>
                                        <td>{{ $control->funding_source === 'commission' ? 'Commission' : ($control->funding_source === 'broker_fee' ? 'Broker charge' : 'Not recorded') }}</td>
                                        <td>{{ $control->permitted_limit !== null ? money((string) $control->permitted_limit) : 'Not set' }}</td>
                                        <td>{{ $control->displayStatus() }}</td>
                                    </tr>
                                @endforeach
                                @foreach ($activeRules as $rule)
                                    <tr>
                                        <td>Rule</td>
                                        <td><strong>{{ $rule->name }}</strong>@if ($rule->scheme) · {{ $rule->scheme->scheme_code }}@endif</td>
                                        <td>
                                            {{ ucfirst((string) $rule->action) }}
                                            @if (filled($rule->adjustment_value))
                                                @if ($rule->calculation_basis === 'percent')
                                                    {{ rtrim(rtrim((string) $rule->adjustment_value, '0'), '.') }}%
                                                @elseif ($rule->calculation_basis === 'amount')
                                                    {{ money((string) $rule->adjustment_value) }}
                                                @endif
                                            @endif
                                        </td>
                                        <td>{{ $rule->funding_source === 'commission' ? 'Commission' : ($rule->funding_source === 'broker_fee' ? 'Broker charge' : 'Not recorded') }}</td>
                                        <td>{{ $rule->permitted_limit !== null ? money((string) $rule->permitted_limit) : 'Not set' }}</td>
                                        <td>{{ $rule->isAuthorised() ? 'Active' : 'Active, not approved' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </details>
        </section>

        <section class="card studio-panel" id="studio-schemes" aria-label="Insurers and schemes">
            <div class="studio-card-head">
                <div>
                    <h2>Insurers &amp; schemes</h2>
                    <p>The list is not exhaustive. A saved discount or increase stays on this scheme and does not change an insurer premium.</p>
                </div>
            </div>
            <form class="studio-filters" method="get" action="{{ route('pricing.index') }}">
                <input type="hidden" name="section" value="schemes">
                <input class="studio-search" name="q" value="{{ request('q') }}" placeholder="Insurer or scheme" aria-label="Insurer or scheme">
                <select name="provider" aria-label="Provider" data-plain>
                    <option value="">Provider · All</option>
                    @foreach (['nvt' => 'NVT', 'open_gi' => 'Open GI', 'direct' => 'Direct'] as $value => $label)
                        <option value="{{ $value }}" @selected(request('provider') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <select name="product" aria-label="Product" data-plain>
                    <option value="">Product · All</option>
                    @foreach ($products as $product)
                        <option value="{{ $product }}" @selected(request('product') === $product)>{{ $product }}</option>
                    @endforeach
                </select>
                <button class="btn btn-secondary" type="submit">Filter</button>
            </form>
            <div class="table-wrap">
                <table class="studio-table">
                    <thead>
                        <tr>
                            <th>Provider</th>
                            <th>Product</th>
                            <th>Insurer</th>
                            <th>Scheme</th>
                            <th>Status</th>
                            <th>Adjustment</th>
                            <th>Source</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($schemes as $scheme)
                            @php
                                $control = $scheme->control;
                                $status = ucfirst($scheme->discovery_status);
                                $adjustment = $control?->displayStatus() ?? 'No adjustment';
                            @endphp
                            <tr>
                                <td><strong>{{ $scheme->provider === 'open_gi' ? 'Open GI' : ($scheme->provider === 'nvt' ? 'NVT' : 'Direct') }}</strong></td>
                                <td>{{ $scheme->product_code }}</td>
                                <td><strong>{{ $scheme->insurer_name ?: 'Not named' }}</strong></td>
                                <td>
                                    <span class="chip">{{ $scheme->scheme_code ?: 'No identifier' }}</span>
                                    @if (filled($scheme->scheme_name) && $scheme->scheme_name !== $scheme->scheme_code)
                                        <small>{{ $scheme->scheme_name }}</small>
                                    @endif
                                </td>
                                <td><span class="chip"><span class="dot dot-blue"></span>{{ $status }}{{ $control && ! $control->active ? ' · hidden in Eòlas' : '' }}</span></td>
                                <td><span class="chip"><span @class(['dot', 'dot-green' => $adjustment === 'Active', 'dot-amber' => $adjustment === 'Requires approval / configuration', 'dot-slate' => ! in_array($adjustment, ['Active', 'Requires approval / configuration'], true)])></span>{{ $adjustment }}</span></td>
                                <td class="studio-source">{{ $scheme->source_label }}</td>
                                <td>
                                    <div class="studio-actions">
                                        @if ($canManage && $control)
                                            <button class="studio-icon" type="button" data-studio-config aria-controls="scheme-{{ $scheme->id }}" aria-expanded="false" data-tooltip="Configure scheme" aria-label="Configure {{ $scheme->insurer_name ?: 'scheme' }}">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                                            </button>
                                            <button class="studio-icon is-reset" type="button" data-studio-reset="scheme-form-{{ $scheme->id }}" data-tooltip="Reset adjustment" aria-label="Reset {{ $scheme->insurer_name ?: 'scheme' }}">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg>
                                            </button>
                                        @endif
                                        <a class="studio-icon is-audit" href="#studio-audit" data-tooltip="View source audit" aria-label="Audit {{ $scheme->insurer_name ?: 'scheme' }}">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="13" y2="17"/></svg>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                            @if ($canManage && $control)
                                @php $openForm = (string) old('scheme_id') === (string) $scheme->id; @endphp
                                <tr class="studio-config" id="scheme-{{ $scheme->id }}" data-scheme-form="{{ route('pricing.schemes.form', $scheme) }}" @if ($openForm) data-loaded="1" @else hidden @endif>
                                    <td colspan="8">
                                        @if ($openForm)
                                            @include('pricing.scheme-form', ['control' => $control, 'status' => $status])
                                        @endif
                                    </td>
                                </tr>
                            @endif
                        @empty
                            <tr><td colspan="8">No schemes are stored for this brand yet. Sync reads saved quotation responses and does not contact a provider.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($schemes->total() > 0)
                <div class="studio-pager">{{ $schemes->links() }}</div>
            @endif
        </section>

        <section class="card studio-panel" id="studio-audit" aria-label="Change history">
            <div class="studio-card-head">
                <h2>Change history</h2>
                <span class="chip"><span class="dot dot-slate"></span>{{ $audits->total() }} recorded {{ \Illuminate\Support\Str::plural('change', $audits->total()) }}</span>
            </div>
            @if ($audits->isEmpty())
                <p>No scheme changes are recorded for this brand.</p>
            @else
                <div class="studio-history">
                    @foreach ($audits as $audit)
                        <div class="studio-history-item">
                            <strong>{{ $audit->summary }}</strong>
                            <span class="chip"><span class="dot dot-slate"></span>{{ uk_datetime($audit->created_at) }} · {{ $audit->user?->name ?? 'Eòlas' }} · {{ $audit->action }}</span>
                        </div>
                    @endforeach
                </div>
                @if ($audits->total() > 0)
                    <div class="studio-pager">{{ $audits->links() }}</div>
                @endif
            @endif
        </section>
        @endif
    </div>
    <script>
        const loadSchemeForm = (row) => {
            if (!(row instanceof HTMLElement) || row.dataset.loaded === '1' || !row.dataset.schemeForm) {
                return Promise.resolve();
            }

            row.dataset.loaded = '1';
            const cell = row.querySelector('td');

            return fetch(row.dataset.schemeForm, { headers: { Accept: 'text/html' } })
                .then((response) => (response.ok ? response.text() : Promise.reject()))
                .then((html) => {
                    if (cell) {
                        cell.innerHTML = html;
                    }
                })
                .catch(() => {
                    row.dataset.loaded = '0';

                    if (cell) {
                        cell.textContent = 'This form could not be loaded. Try Configure again.';
                    }
                });
        };
        document.querySelectorAll('[data-studio-config]').forEach((button) => {
            button.addEventListener('click', () => {
                const panel = document.getElementById(button.getAttribute('aria-controls') || '');
                const willOpen = panel instanceof HTMLElement && panel.hidden;
                document.querySelectorAll('.studio-config').forEach((row) => { row.hidden = true; });
                document.querySelectorAll('[data-studio-config]').forEach((item) => item.setAttribute('aria-expanded', 'false'));
                if (panel instanceof HTMLElement && willOpen) {
                    panel.hidden = false;
                    button.setAttribute('aria-expanded', 'true');
                    loadSchemeForm(panel);
                }
            });
        });
        document.querySelectorAll('[data-studio-reset]').forEach((button) => {
            button.addEventListener('click', () => {
                const row = document.getElementById((button.dataset.studioReset || '').replace('scheme-form-', 'scheme-'));
                const applyReset = () => {
                    const form = document.getElementById(button.dataset.studioReset || '');
                    if (!(form instanceof HTMLFormElement)) {
                        return;
                    }
                    const direction = form.querySelector('[name="adjustment_direction"]');
                    const value = form.querySelector('[name="adjustment_value"]');
                    if (direction instanceof HTMLSelectElement) {
                        direction.value = 'none';
                    }
                    if (value instanceof HTMLInputElement) {
                        value.value = '0.00';
                    }
                    form.closest('.studio-config')?.removeAttribute('hidden');
                };

                if (row instanceof HTMLElement && row.dataset.loaded !== '1') {
                    row.hidden = false;
                    loadSchemeForm(row).then(applyReset);
                    return;
                }

                applyReset();
            });
        });
    </script>
@endsection
