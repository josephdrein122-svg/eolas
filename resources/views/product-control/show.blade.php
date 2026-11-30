@extends('layouts.app')
@section('content')
    @php
        $schemeCount = $schemes->count();
        $schemeLabel = $schemeCount === 1 ? '1 stored scheme' : $schemeCount.' stored schemes';
        $canConfigure = auth()->user()->hasPermission('products.configure');
    @endphp
    <div class="product-setup">
    <p class="setup-crumb"><a href="{{ route('product-control.index') }}">Product control</a><span aria-hidden="true">›</span><span>{{ $product->name }}</span></p>
    <header class="page-header">
        <div>
            <h1>
                <span>{{ $product->name }}</span>
                <span class="product-chip"><span class="work-dot {{ $schemeCount > 0 ? 'is-green' : 'is-slate' }}"></span>{{ $schemeLabel }}</span>
                <x-info-tip>Saving these settings does not contact an insurer or change an issued policy.</x-info-tip>
            </h1>
            <p>{{ $product->code }} · {{ $product->description }}</p>
        </div>
        @if ($tab === 'overview' && is_array($channels ?? null) && $canConfigure)
            <button class="btn btn-primary product-configure" type="submit" form="broker-settings">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                Save broker settings
            </button>
        @endif
    </header>
    @if ($errors->any())
        <div class="banner" role="alert">{{ $errors->first() }}</div>
    @endif
    <nav class="tabs" aria-label="Product control">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('product-control.show', ['product' => $product, 'tab' => $key]) }}" @class(['active' => $tab === $key])>{{ $label }}</a>
        @endforeach
    </nav>
    @if ($tab === 'overview')
        <div class="setup-grid">
            <div class="setup-main">
            @if (is_array($channels ?? null))
                @if ($canConfigure)
                    <form id="broker-settings" method="post" action="{{ route('product-control.channels.store', $product) }}" data-wait="Saving broker product settings">
                        @csrf
                        <section class="card card-pad">
                            <div class="setup-card-head">
                                <h2>This broker</h2>
                                <p>These settings belong to the broker you are working in. Saving this form does not contact an insurer and does not authorise a quotation request.</p>
                            </div>
                            <div class="setup-toggles">
                                <div class="setup-toggle"><span>Aggregator</span><span class="setup-state"><span class="work-dot is-slate"></span>Off</span></div>
                                <div class="setup-toggle"><span>Submission authorisation</span><span class="setup-state"><span class="work-dot is-slate"></span>Off</span></div>
                                <div class="setup-toggle"><span>Online purchase</span><span class="setup-state"><span class="work-dot is-slate"></span>Off</span></div>
                                <label class="setup-toggle"><span>Available for public Quote &amp; Buy</span><span class="setup-switch"><input type="checkbox" name="public_quote" value="1" @checked($channels['public_quote'])><span class="setup-switch-face" aria-hidden="true"></span></span></label>
                                <label class="setup-toggle"><span>Available to internal agents</span><span class="setup-switch"><input type="checkbox" name="internal_agent" value="1" @checked($channels['internal_agent'])><span class="setup-switch-face" aria-hidden="true"></span></span></label>
                                <label class="setup-toggle"><span>Rating enabled for this broker</span><span class="setup-switch"><input type="checkbox" name="rating_enabled" value="1" @checked($channels['rating_enabled'])><span class="setup-switch-face" aria-hidden="true"></span></span></label>
                            </div>
                            <div class="setup-fields">
                                <div class="field"><label for="channel_provider">Rating provider</label><input id="channel_provider" name="provider" value="{{ $channels['provider'] }}" maxlength="80"></div>
                                <div class="field"><label for="channel_product_code">Product code</label><input id="channel_product_code" name="product_code" value="{{ $channels['product_code'] }}" maxlength="40"></div>
                                <div class="field"><label for="channel_branch">Branch</label><input id="channel_branch" name="branch" value="{{ $channels['branch'] }}" maxlength="80" placeholder="Branch record"></div>
                                <div class="field"><label for="channel_scheme">Scheme</label><input id="channel_scheme" name="scheme" value="{{ $channels['scheme'] }}" maxlength="80" placeholder="Scheme record"></div>
                                <p class="hint setup-span">Record a confirmed code. Taxi’s confirmed NVT product is TX. Private Car uses product MV, vehicle type PC and source GCTM. Branch, scheme, panel, intermediary, credentials reference, distribution channel and effective dates are broker records. They do not gate the Taxi request.</p>
                                <div class="field"><label for="channel_panel">Insurer panel</label><input id="channel_panel" name="insurer_panel" value="{{ $channels['insurer_panel'] }}" maxlength="160" placeholder="Broker insurer panel"></div>
                                <div class="field"><label for="channel_intermediary">Broker or intermediary identifier</label><input id="channel_intermediary" name="intermediary" value="{{ $channels['intermediary'] }}" maxlength="80" placeholder="Identifier"></div>
                                <div class="field setup-span"><label for="channel_credentials">Credentials reference</label><input id="channel_credentials" name="credentials_reference" value="{{ $channels['credentials_reference'] }}" maxlength="80" placeholder="A name for the stored credential. Do not enter the secret."><p class="hint">A name for the stored credential. Do not enter the secret.</p></div>
                                <div class="field"><label for="channel_distribution">Distribution channel</label>
                                    <select id="channel_distribution" name="distribution_channel">
                                        <option value="">Not recorded</option>
                                        <option value="public" @selected($channels['distribution_channel'] === 'public')>Public Quote &amp; Buy</option>
                                        <option value="internal" @selected($channels['distribution_channel'] === 'internal')>Internal agents</option>
                                        <option value="both" @selected($channels['distribution_channel'] === 'both')>Public and internal</option>
                                    </select>
                                </div>
                                <div class="field"><label for="channel_environment">Environment</label>
                                    <select id="channel_environment" name="environment">
                                        <option value="">Not recorded</option>
                                        <option value="uat" @selected($channels['environment'] === 'uat')>Open GI</option>
                                        <option value="production" @selected($channels['environment'] === 'production')>Open GI Live</option>
                                    </select>
                                </div>
                                <div class="field"><label for="channel_from">Effective from</label><input id="channel_from" type="date" name="effective_from" value="{{ $channels['effective_from'] }}"></div>
                                <div class="field"><label for="channel_until">Effective until</label><input id="channel_until" type="date" name="effective_until" value="{{ $channels['effective_until'] }}"></div>
                                <div class="field setup-span"><label for="channel_instructions">Underwriting instructions</label><textarea id="channel_instructions" name="instructions" rows="4" maxlength="500" placeholder="Enter underwriting notes or instructions for this product...">{{ $channels['instructions'] }}</textarea></div>
                            </div>
                        </section>
                        <section class="card card-pad">
                            <div class="setup-card-head">
                                <h2>Applicable commercial rules</h2>
                            </div>
                            @forelse ($publishedRules as $rule)
                                <p>{{ $rule->name }} · {{ $rule->kind->label() }} · published</p>
                            @empty
                                <div class="setup-note">No published commercial rule is stored for this broker and product. Insurer premiums are not altered here.</div>
                            @endforelse
                        </section>
                        <div class="setup-save">
                            <button class="btn btn-primary product-configure" type="submit">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                                Save broker settings
                            </button>
                        </div>
                    </form>
                @else
                    <section class="card card-pad">
                        <div class="setup-card-head">
                            <h2>This broker</h2>
                            <p>These settings belong to the broker you are working in. Saving this form does not contact an insurer and does not authorise a quotation request.</p>
                        </div>
                        <div class="setup-toggles">
                            <div class="setup-toggle"><span>Aggregator</span><span class="setup-state"><span class="work-dot is-slate"></span>Off</span></div>
                            <div class="setup-toggle"><span>Submission authorisation</span><span class="setup-state"><span class="work-dot is-slate"></span>Off</span></div>
                            <div class="setup-toggle"><span>Online purchase</span><span class="setup-state"><span class="work-dot is-slate"></span>Off</span></div>
                        </div>
                    </section>
                @endif
                @if ($mappingReport !== [])
                    <section class="card card-pad">
                    <h2>Open GI Home mapping</h2>
                    <p>No Home question is confirmed against an Open GI scheme. This table does not add XML tags.</p>
                    <div class="table-wrap"><table>
                        <thead><tr><th>Question</th><th>Field</th><th>Type</th><th>Mapped</th><th>Enumeration</th><th>Missing</th><th>Conditional</th></tr></thead>
                        <tbody>
                        @foreach ($mappingReport as $row)
                            <tr>
                                <td>{{ $row['question'] }}</td>
                                <td>{{ $row['field'] }}</td>
                                <td>{{ $row['type'] }}</td>
                                <td>No</td>
                                <td>Not known</td>
                                <td>{{ $row['missing'] }}</td>
                                <td>{{ $row['conditional'] ?? 'None confirmed' }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                    <p class="hint">A verified scheme may still require questions that are not in this list. None has been added.</p>
                    </section>
                @endif
                @if ($privateCarGaps !== [])
                    <section class="card card-pad">
                    <h2>Private Car rating gaps</h2>
                    <ul>
                        @foreach ($privateCarGaps as $gap)
                            <li>{{ $gap }}</li>
                        @endforeach
                    </ul>
                    </section>
                @endif
            @endif
            </div>
            <aside class="setup-rail">
                <section class="card card-pad">
                    <p class="setup-kicker">Overview</p>
                    <p class="setup-metric">{{ $schemeCount === 1 ? '1 scheme' : $schemeCount.' schemes' }}</p>
                    <p>{{ $schemes->count() }} schemes are stored for this product. Insurer prices returned by NVT or another provider are not edited here.</p>
                </section>
                <section class="card card-pad">
                    <h2>Pricing &amp; governance guardrails</h2>
                    <p>Fees and Riviera discounts can be drafted here. Insurer-funded discounts, vehicle limits and postcode outcomes stay in preview until their authority and approval are complete. None of these screens change an NVT premium or an issued policy.</p>
                </section>
            </aside>
        </div>
    @elseif ($tab === 'insurers')
        <section class="card card-pad">
            <h2>Local new-business availability</h2>
            <p>Switching an insurer off here stops Eòlas treating that insurer as available for new business. It does not disable the insurer inside NVT, and it does not cancel a policy.</p>
            @forelse ($schemes->unique('insurer_id') as $scheme)
                @php $state = $availabilities->first(fn ($row) => $row->insurer_id === $scheme->insurer_id && $row->scheme_id === null); @endphp
                <p><strong>{{ $scheme->insurer->name }}</strong>
                    @if ($state)
                        · {{ $state->new_business_enabled ? 'Locally enabled for new business' : 'Locally suspended for new business' }} · {{ $state->reason }}
                    @else
                        · No local suspension. A price appears only when the provider returns one.
                    @endif
                </p>
            @empty
                <p class="muted">No insurer is stored against a scheme for this product.</p>
            @endforelse
            @if (auth()->user()->hasPermission('insurers.toggle') && $schemes->isNotEmpty())
                <button class="btn" type="button" data-open="availability-modal">Change local availability</button>
                <div class="modal" id="availability-modal">
                    <div class="modal-backdrop" data-close></div>
                    <div class="modal-card modal-wide" role="dialog" aria-modal="true" aria-labelledby="availability-title">
                        <div class="ops-card-head"><h2 id="availability-title">Emergency local availability</h2><button class="btn" type="button" data-close>Close</button></div>
                        <form method="post" action="{{ route('product-control.availability.store', $product) }}">
                            @csrf
                            <div class="field"><label for="insurer_id">Insurer</label>
                                <select id="insurer_id" name="insurer_id">@foreach ($schemes->unique('insurer_id') as $scheme)<option value="{{ $scheme->insurer_id }}">{{ $scheme->insurer->name }}</option>@endforeach</select>
                            </div>
                            <div class="field"><label for="new_business_enabled">New business</label>
                                <select id="new_business_enabled" name="new_business_enabled"><option value="1">Enabled locally</option><option value="0">Suspended for new business</option></select>
                            </div>
                            <div class="field"><label for="reason">Reason</label><input id="reason" name="reason" required maxlength="500"></div>
                            <label class="checkline"><input type="checkbox" name="confirmed" value="1"> I confirm this emergency stop or reinstatement. It does not cancel a policy or change NVT.</label>
                            <button class="btn btn-primary" type="submit">Save local availability</button>
                        </form>
                    </div>
                </div>
            @endif
        </section>
    @elseif ($tab === 'schemes')
        <section class="card">
            <div class="table-wrap"><table>
                <thead><tr><th>Scheme</th><th>Insurer</th><th>Code</th><th>Status</th><th>Rating</th></tr></thead>
                <tbody>
                @forelse ($schemes as $scheme)
                    <tr>
                        <td>{{ $scheme->name }}</td>
                        <td>{{ $scheme->insurer->name }}</td>
                        <td>{{ $scheme->code }}</td>
                        <td>{{ $scheme->status->label() }}</td>
                        <td>Stored scheme only. This screen does not change its rating source.</td>
                    </tr>
                @empty
                    <tr><td colspan="5">No scheme is stored for this product.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>
    @elseif ($tab === 'terms')
        <section class="card card-pad">
            <h2>Special terms and instructions</h2>
            <p>A scheme-specific arrangement is listed ahead of a product-wide one. Publishing a record does not change an insurer premium. If the provider has no discount mechanism, the arrangement stays recorded and is not executable through the API.</p>
            <h3>Current published arrangements</h3>
            @php
                $today = now()->toDateString();
                $currentAgreements = $agreements->filter(function ($agreement) use ($today): bool {
                    if ($agreement->status->value !== 'published') {
                        return false;
                    }

                    $starts = $agreement->effective_from === null || $agreement->effective_from->toDateString() <= $today;
                    $ends = $agreement->effective_until === null || $agreement->effective_until->toDateString() >= $today;

                    return $starts && $ends;
                });
            @endphp
            @forelse ($currentAgreements as $agreement)
                <article>
                    <h3>{{ $agreement->name }}</h3>
                    <p>{{ $agreement->scheme?->name ?? 'Whole product' }}</p>
                    <p class="muted">Not applied to insurer premiums. This record is not sent to NVT.</p>
                </article>
            @empty
                <p class="muted">No published arrangement is inside its effective dates.</p>
            @endforelse
            @foreach ($agreements->reject(fn ($agreement) => $currentAgreements->contains('id', $agreement->id)) as $agreement)
                <article>
                    <h3>{{ $agreement->name }}</h3>
                    <p>{{ $agreement->category->label() }} · {{ $agreement->status->label() }} · {{ $agreement->insurer?->name }} · {{ $agreement->scheme?->name ?? 'Whole product' }} · {{ $agreement->channel ?? 'Any channel' }} · {{ $agreement->transaction_type ?? 'Any transaction' }}</p>
                    <p>{{ $agreement->authority_source }}</p>
                    @if ($agreement->effective_from || $agreement->effective_until)
                        <p>{{ $agreement->effective_from ? uk_date($agreement->effective_from) : 'Open start' }} to {{ $agreement->effective_until ? uk_date($agreement->effective_until) : 'open end' }}</p>
                    @endif
                    <p class="hint">Not applied to insurer premiums.</p>
                    @if ($agreement->status->value === 'published')
                        <p>Outside its effective dates.</p>
                    @endif
                    @if ($agreement->status->value === 'draft' && auth()->user()->hasPermission('insurer_agreements.draft'))
                        <form method="post" action="{{ route('insurer-agreements.submit', $agreement) }}">@csrf<button class="btn" type="submit">Submit for approval</button></form>
                    @endif
                    @if ($agreement->status->value === 'pending_approval' && auth()->user()->hasPermission('insurer_agreements.approve') && $agreement->created_by !== auth()->id())
                        <form method="post" action="{{ route('insurer-agreements.approve', $agreement) }}">@csrf<button class="btn" type="submit">Approve</button></form>
                    @endif
                    @if ($agreement->status->value === 'approved' && auth()->user()->hasPermission('insurer_agreements.publish') && $agreement->created_by !== auth()->id())
                        <form method="post" action="{{ route('insurer-agreements.publish', $agreement) }}">@csrf<button class="btn" type="submit">Publish record</button></form>
                    @endif
                </article>
            @endforeach
            @foreach ($instructions as $instruction)
                <article>
                    <h3>{{ $instruction->title }}</h3>
                    <p>{{ $instruction->category->label() }} · {{ ucfirst($instruction->status) }} @if($instruction->pinned) · Pinned @endif</p>
                    <p>{{ $instruction->body }}</p>
                </article>
            @endforeach
            <div class="form-actions">
                @if (auth()->user()->hasPermission('insurer_agreements.draft') && $schemes->isNotEmpty())
                    <button class="btn" type="button" data-open="agreement-modal">Draft an agreement</button>
                @endif
                @if (auth()->user()->hasPermission('insurer_instructions.manage'))
                    <button class="btn" type="button" data-open="instruction-modal">Record an instruction</button>
                @endif
            </div>
        </section>
        @if (auth()->user()->hasPermission('insurer_agreements.draft') && $schemes->isNotEmpty())
            <div class="modal" id="agreement-modal">
                <div class="modal-backdrop" data-close></div>
                <div class="modal-card modal-wide" role="dialog" aria-modal="true" aria-labelledby="agreement-title">
                    <div class="ops-card-head"><h2 id="agreement-title">Draft an agreement</h2><button class="btn" type="button" data-close>Close</button></div>
                <form method="post" action="{{ route('product-control.agreements.store', $product) }}">
                    @csrf
                    <div class="field"><label for="agreement_insurer">Insurer</label>
                        <select id="agreement_insurer" name="insurer_id">@foreach ($schemes->unique('insurer_id') as $scheme)<option value="{{ $scheme->insurer_id }}">{{ $scheme->insurer->name }}</option>@endforeach</select>
                    </div>
                    <div class="field"><label for="agreement_scheme">Scheme</label>
                        <select id="agreement_scheme" name="scheme_id"><option value="">Whole product</option>@foreach ($schemes as $scheme)<option value="{{ $scheme->id }}">{{ $scheme->name }}</option>@endforeach</select>
                    </div>
                    <div class="field"><label for="category">Category</label>
                        <select id="category" name="category">@foreach ($categories as $category)<option value="{{ $category->value }}">{{ $category->label() }}</option>@endforeach</select>
                    </div>
                    <div class="field"><label for="name">Name</label><input id="name" name="name" required maxlength="160"></div>
                    <div class="field"><label for="authority_source">Source of authority</label><input id="authority_source" name="authority_source" required maxlength="500"></div>
                    <div class="field"><label for="reference">Agreement reference</label><input id="reference" name="reference" maxlength="80"></div>
                    <div class="field"><label for="channel">Channel</label>
                        <select id="channel" name="channel"><option value="">Any</option><option value="direct">Direct</option><option value="telephone">Telephone</option><option value="aggregator">Aggregator</option><option value="broker">Broker</option></select>
                    </div>
                    <div class="field"><label for="transaction_type">Transaction</label>
                        <select id="transaction_type" name="transaction_type"><option value="">Any</option><option value="new_business">New business</option><option value="renewal">Renewal</option><option value="mta">Mid-term adjustment</option></select>
                    </div>
                    <div class="field"><label for="rate_summary">Recorded term</label><input id="rate_summary" name="rate_summary" maxlength="500"></div>
                    <div class="field"><label for="effective_from">Effective from</label><input id="effective_from" type="date" name="effective_from"></div>
                    <div class="field"><label for="effective_until">Effective until</label><input id="effective_until" type="date" name="effective_until"></div>
                    <button class="btn btn-primary" type="submit">Save draft</button>
                </form>
                </div>
            </div>
        @endif
        @if (auth()->user()->hasPermission('insurer_instructions.manage'))
            <div class="modal" id="instruction-modal">
                <div class="modal-backdrop" data-close></div>
                <div class="modal-card modal-wide" role="dialog" aria-modal="true" aria-labelledby="instruction-title">
                    <div class="ops-card-head"><h2 id="instruction-title">Record an instruction</h2><button class="btn" type="button" data-close>Close</button></div>
                <form method="post" action="{{ route('product-control.instructions.store', $product) }}">
                    @csrf
                    <div class="field"><label for="instruction_category">Category</label>
                        <select id="instruction_category" name="category">@foreach ($instructionCategories as $category)<option value="{{ $category->value }}">{{ $category->label() }}</option>@endforeach</select>
                    </div>
                    <div class="field"><label for="title">Title</label><input id="title" name="title" required maxlength="160"></div>
                    <div class="field"><label for="body">Instruction</label><textarea id="body" name="body" rows="4" required></textarea></div>
                    <div class="field"><label for="supersedes_id">Supersedes</label>
                        <select id="supersedes_id" name="supersedes_id"><option value="">None</option>@foreach ($instructions->where('status', 'active') as $instruction)<option value="{{ $instruction->id }}">{{ $instruction->title }}</option>@endforeach</select>
                    </div>
                    <label><input type="checkbox" name="pinned" value="1"> Pin on the quotation</label>
                    <label><input type="checkbox" name="requires_acknowledgement" value="1"> Ask the agent to acknowledge</label>
                    <button class="btn btn-primary" type="submit">Save instruction</button>
                </form>
                </div>
            </div>
        @endif
    @elseif ($tab === 'history')
        <section class="card">
            <div class="table-wrap"><table>
                <thead><tr><th>When</th><th>Who</th><th>Action</th><th>Reason</th></tr></thead>
                <tbody>
                @forelse ($audits as $audit)
                    <tr>
                        <td>{{ uk_datetime($audit->created_at) }}</td>
                        <td>{{ $audit->user?->name ?? 'Unknown' }}</td>
                        <td>{{ $audit->action }}</td>
                        <td>{{ $audit->reason ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4">No commercial change has been recorded for this product.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>
    @elseif ($tab === 'pricing')
        @include('product-control.partials.rules', ['group' => 'pricing', 'heading' => 'Fees and discounts', 'intro' => 'A Riviera fee or broker-funded discount can be published for local resolution. An insurer-funded discount stays recorded and is not taken off an NVT premium. Discounts are never added together.'])
    @elseif ($tab === 'eligibility')
        @include('product-control.partials.rules', ['group' => 'eligibility', 'heading' => 'Eligibility', 'intro' => 'Vehicle, value and referral conditions are insurer-controlled. They can be recorded and previewed. They cannot override an insurer decision or change a premium. Channel restrictions are Riviera distribution controls.'])
    @elseif ($tab === 'postcodes')
        @include('product-control.partials.rules', ['group' => 'postcode', 'heading' => 'Postcode rules', 'intro' => 'Use a full postcode, outward code, district, area or a zone of area codes. Geographic changes need compliance approval before publication.'])
    @elseif ($tab === 'simulation')
        @include('product-control.partials.simulation', ['simulation' => session('simulation')])
    @else
        <section class="card card-pad">
            <h2>{{ $tabs[$tab] }}</h2>
            <p>This control is read-only. It does not change the public journey, a renewal invitation, insurer performance, or an issued policy.</p>
        </section>
    @endif
    </div>
@endsection
