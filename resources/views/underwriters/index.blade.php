@extends('layouts.app')
@section('content')
    @php
        $kindLabel = ['insurer' => 'Insurer', 'mga' => 'MGA', 'other' => 'Other'];
        $query = request()->except('page');
    @endphp
    <div class="uw">
        <header class="home-hero">
            <div>
                <p class="home-kicker">Insurance</p>
                <h1>Insurers &amp; Underwriters <x-info-tip>Insurers and underwriting contacts for {{ $currentBrand->name ?? 'this broker' }}.</x-info-tip></h1>
                <p>Organisations and contacts for {{ $currentBrand->name ?? 'this broker' }}.</p>
            </div>
            <div class="uw-actions">
                <a class="uw-outline" href="{{ route('underwriters.matrix.index') }}">
                    <svg class="line-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16M4 12h16M4 19h10" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
                    Open Insurer Matrix
                </a>
                @if ($canManage)
                    <button class="home-new" type="button" data-open="add-organisation">
                        <svg class="line-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
                        Add organisation
                    </button>
                @endif
            </div>
        </header>

        @if (session('status'))
            <div class="banner" role="status">{{ session('status') }}</div>
        @endif

        <nav class="customer-tabs" aria-label="Directory">
            <a @class(['is-current' => $tab === 'organisations']) href="{{ route('underwriters.index', array_merge($query, ['tab' => 'organisations'])) }}">Organisations</a>
            <a @class(['is-current' => $tab === 'contacts']) href="{{ route('underwriters.index', array_merge($query, ['tab' => 'contacts'])) }}">Contacts</a>
        </nav>

        <section class="uw-metrics" aria-label="Directory summary">
            <article><svg class="line-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V6l8-3 8 3v14M9 20v-6h6v6" fill="none" stroke="currentColor" stroke-width="1.6"/></svg><span>Organisations</span><strong>{{ $metrics['organisations'] }}</strong></article>
            <article><svg class="line-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M16 19v-1a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v1M9.5 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM20 19v-1a3.5 3.5 0 0 0-2.5-3.35M16.5 5.1a3 3 0 0 1 0 5.8" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg><span>Contacts</span><strong>{{ $metrics['contacts'] }}</strong></article>
            <article><svg class="line-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l7 3v6c0 4.2-2.8 7.4-7 8.5C7.8 19.4 5 16.2 5 12V6l7-3Z" fill="none" stroke="currentColor" stroke-width="1.6"/></svg><span>With appetite</span><strong>{{ $metrics['appetite'] }}</strong></article>
            <article><svg class="line-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 7 10 17l-6-6" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg><span>Active</span><strong>{{ $metrics['active'] }}</strong></article>
        </section>

        <form class="uw-filters" method="get" action="{{ route('underwriters.index') }}">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <label class="uw-search"><span class="sr-only">Search</span><input type="search" name="q" value="{{ $filters['search'] }}" placeholder="{{ $tab === 'contacts' ? 'Search contacts' : 'Search organisations' }}" maxlength="160"></label>
            <select name="kind" aria-label="Kind">
                <option value="">All kinds</option>
                @foreach ($kindLabel as $value => $label)
                    <option value="{{ $value }}" @selected($filters['kind'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <select name="insurer" aria-label="Insurer">
                <option value="">All insurers</option>
                @foreach ($insurerOptions as $option)
                    <option value="{{ $option['value'] }}" @selected($filters['insurer'] === $option['value'])>{{ $option['label'] }}</option>
                @endforeach
            </select>
            <select name="product" aria-label="Product">
                <option value="">All products</option>
                @foreach ($products as $product)
                    <option value="{{ $product->id }}" @selected($filters['product'] === $product->id)>{{ $product->name }}</option>
                @endforeach
            </select>
            <select name="status" aria-label="Status">
                <option value="">All statuses</option>
                <option value="active" @selected($filters['status'] === 'active')>Active</option>
                <option value="inactive" @selected($filters['status'] === 'inactive')>Inactive</option>
            </select>
            <select name="per_page" aria-label="Rows">
                @foreach (\App\Support\PageSize::options() as $size)
                    <option value="{{ $size }}" @selected((int) request('per_page', 10) === $size)>{{ $size }}</option>
                @endforeach
            </select>
            <button class="btn" type="submit">Filter</button>
            <a href="{{ route('underwriters.index', ['tab' => $tab]) }}">Reset</a>
        </form>

        @if ($tab === 'organisations')
            <div class="uw-scroll">
                <table class="uw-table">
                    <thead>
                        <tr>
                            <th>Organisation</th>
                            <th>Kind</th>
                            <th>Products / appetite</th>
                            <th>Status</th>
                            <th>Last confirmed</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($organisations as $organisation)
                            @php
                                $tags = $organisation->appetites->filter(fn ($appetite) => filled($appetite->risk_appetite) || filled($appetite->sporting_occupations) || filled($appetite->vehicle_categories) || filled($appetite->geographical_rules) || filled($appetite->special_instructions))->map(fn ($appetite) => $appetite->product?->name)->filter()->unique();
                                $initials = collect(preg_split('/\s+/', $organisation->name) ?: [])->filter()->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
                            @endphp
                            <tr>
                                <td>
                                    <button class="uw-org" type="button" data-open="org-{{ $organisation->id }}">
                                        <span class="uw-mark">{{ $initials }}</span>
                                        <span><strong>{{ $organisation->name }}</strong></span>
                                    </button>
                                </td>
                                <td>{{ $kindLabel[$organisation->kind] ?? ucfirst($organisation->kind) }}</td>
                                <td>
                                    @if ($tags->isEmpty())
                                        <span class="uw-sub">No appetite recorded</span>
                                    @else
                                        <span class="uw-tags">@foreach ($tags as $tag)<span class="uw-tag">{{ $tag }}</span>@endforeach</span>
                                    @endif
                                </td>
                                <td><span @class(['status-pill', 'is-active' => $organisation->status->value === 'active', 'is-muted' => $organisation->status->value !== 'active'])>{{ $organisation->status->label() }}</span></td>
                                <td>{{ $organisation->information_confirmed_on ? uk_date($organisation->information_confirmed_on) : 'Not confirmed' }}</td>
                                <td><button class="uw-chevron" type="button" data-open="org-{{ $organisation->id }}" aria-label="View {{ $organisation->name }}">›</button></td>
                            </tr>
                        @empty
                            <tr><td colspan="6">No underwriter organisation is recorded for this broker.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $organisations->links() }}
        @else
            <div class="uw-toolbar">
                @if ($canManage && $directoryNames->isNotEmpty())
                    <button class="btn" type="button" data-open="add-contact">Add contact</button>
                @endif
            </div>
            <div class="uw-scroll">
                <table class="uw-table">
                    <thead>
                        <tr>
                            <th>Contact</th>
                            <th>Organisation</th>
                            <th>Email</th>
                            <th>Telephone</th>
                            <th>Last confirmed</th>
                            <th>Status</th>
                            @if ($canManage)<th></th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($contacts as $contact)
                            <tr>
                                <td><strong>{{ $contact->name }}</strong></td>
                                <td>{{ $contact->organisation?->name ?: 'Not recorded' }}</td>
                                <td>{{ $contact->email }}</td>
                                <td>{{ $contact->telephone ?: 'Not recorded' }}</td>
                                <td>{{ $contact->information_confirmed_on ? uk_date($contact->information_confirmed_on) : 'Not confirmed' }}</td>
                                <td><span @class(['status-pill', 'is-active' => $contact->status->value === 'active', 'is-muted' => $contact->status->value !== 'active'])>{{ $contact->status->label() }}</span></td>
                                @if ($canManage)
                                    <td><button class="btn" type="button" data-open="contact-{{ $contact->id }}">Edit</button></td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $canManage ? 7 : 6 }}">No underwriter contact is recorded for this broker.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $contacts->links() }}
        @endif
    </div>

    @if ($canManage)
        <div @class(['drawer', 'open' => $errors->any() && old('form') === 'organisation']) id="add-organisation">
            <div class="drawer-backdrop" data-close></div>
            <div class="drawer-card is-wide">
                @include('underwriters.partials.organisation-form', [
                    'action' => route('underwriters.store'),
                    'organisation' => null,
                    'formKey' => 'organisation',
                    'title' => 'Add organisation',
                    'submit' => 'Save organisation',
                ])
            </div>
        </div>
        <div @class(['drawer', 'open' => $errors->any() && old('form') === 'contact-new']) id="add-contact">
            <div class="drawer-backdrop" data-close></div>
            <div class="drawer-card is-wide">
                <form method="post" action="{{ old('organisation_id') ? route('underwriters.contacts.store', old('organisation_id')) : route('underwriters.index') }}" id="new-contact-form">
                    @csrf
                    <input type="hidden" name="form" value="contact-new">
                    <input type="hidden" name="return_tab" value="contacts">
                    <input type="hidden" name="return_q" value="{{ $filters['search'] }}">
                    <input type="hidden" name="return_kind" value="{{ $filters['kind'] }}">
                    <input type="hidden" name="return_insurer" value="{{ $filters['insurer'] }}">
                    <input type="hidden" name="return_product" value="{{ $filters['product'] }}">
                    <input type="hidden" name="return_status" value="{{ $filters['status'] }}">
                    <input type="hidden" name="return_per_page" value="{{ request('per_page') }}">
                    <header class="drawer-head"><h2>Add contact</h2><button class="btn" type="button" data-close>Close</button></header>
                    <div class="drawer-body">
                        <div class="field"><label for="new-contact-organisation">Organisation</label>
                            <select id="new-contact-organisation" name="organisation_id" required data-contact-organisation>
                                <option value="">Choose an organisation</option>
                                @foreach ($directoryNames as $organisation)
                                    <option value="{{ $organisation->id }}" data-action="{{ route('underwriters.contacts.store', $organisation) }}" @selected(old('organisation_id') === $organisation->id)>{{ $organisation->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="uw-fields">
                            <div class="field is-wide"><label for="contact-name-contact-new">Contact name</label><input id="contact-name-contact-new" name="name" value="{{ old('form') === 'contact-new' ? old('name') : '' }}" required maxlength="120"></div>
                            <div class="field"><label for="contact-email-contact-new">Email</label><input id="contact-email-contact-new" name="email" type="email" value="{{ old('form') === 'contact-new' ? old('email') : '' }}" required maxlength="160"></div>
                            <div class="field"><label for="contact-phone-contact-new">Telephone</label><input id="contact-phone-contact-new" name="telephone" value="{{ old('form') === 'contact-new' ? old('telephone') : '' }}" maxlength="40"></div>
                            <div class="field is-wide"><label for="contact-source-contact-new">Source of information</label><input id="contact-source-contact-new" name="information_source" value="{{ old('form') === 'contact-new' ? old('information_source') : '' }}" required maxlength="500"></div>
                            <div class="field"><label for="contact-confirmed-contact-new">Last confirmed</label><input id="contact-confirmed-contact-new" name="information_confirmed_on" type="date" value="{{ old('form') === 'contact-new' ? old('information_confirmed_on') : '' }}"></div>
                            <div class="field"><label for="contact-status-contact-new">Status</label>
                                <select id="contact-status-contact-new" name="status" required>
                                    <option value="active" @selected(old('status', 'active') === 'active')>Active</option>
                                    <option value="inactive" @selected(old('status') === 'inactive')>Inactive</option>
                                </select>
                            </div>
                        </div>
                        <p class="hint">A recorded contact is not confirmation of submission authority. No email is sent.</p>
                    </div>
                    <footer class="drawer-foot">
                        <button class="btn" type="button" data-close>Cancel</button>
                        <button class="btn btn-navy" type="submit">Save contact</button>
                    </footer>
                </form>
            </div>
        </div>
    @endif

    @foreach ($organisations as $organisation)
        <div class="drawer" id="org-{{ $organisation->id }}">
            <div class="drawer-backdrop" data-close></div>
            <div class="drawer-card is-wide">
                <header class="drawer-head">
                    <div>
                        <h2>{{ $organisation->name }}</h2>
                        <p>{{ $kindLabel[$organisation->kind] ?? ucfirst($organisation->kind) }} · {{ $organisation->status->label() }}</p>
                    </div>
                    <button class="btn" type="button" data-close>Close</button>
                </header>
                <div class="drawer-body">
                    <dl class="detail-rows">
                        <div><dt>Linked insurer</dt><dd>{{ $organisation->insurer?->name ?: 'Not recorded' }}</dd></div>
                        <div><dt>Products</dt><dd>{{ $organisation->products->pluck('name')->join(', ') ?: 'Not recorded' }}</dd></div>
                        <div><dt>Response time</dt><dd>{{ $organisation->typical_response_time ?: 'Not recorded' }}</dd></div>
                        <div><dt>Presentation</dt><dd>{{ $organisation->preferred_presentation ?: 'Not recorded' }}</dd></div>
                        <div><dt>Source</dt><dd>{{ $organisation->information_source }}</dd></div>
                        <div><dt>Last confirmed</dt><dd>{{ $organisation->information_confirmed_on ? uk_date($organisation->information_confirmed_on) : 'Not confirmed' }}</dd></div>
                        <div><dt>Risk appetite</dt><dd>{{ $organisation->risk_appetite ?: 'Not recorded' }}</dd></div>
                        <div><dt>Occupations</dt><dd>{{ $organisation->occupations ?: 'Not recorded' }}</dd></div>
                        <div><dt>Vehicles</dt><dd>{{ $organisation->vehicle_categories ?: 'Not recorded' }}</dd></div>
                        <div><dt>Geography</dt><dd>{{ $organisation->geographical_restrictions ?: 'Not recorded' }}</dd></div>
                        <div><dt>Referrals</dt><dd>{{ $organisation->referral_conditions ?: 'Not recorded' }}</dd></div>
                        <div><dt>Arrangements</dt><dd>{{ $organisation->special_arrangements ?: 'Not recorded' }}</dd></div>
                    </dl>
                    <h3>Product appetite</h3>
                    @forelse ($organisation->appetites as $appetite)
                        <p><strong>{{ $appetite->product?->name ?: 'Product' }}</strong> · {{ $appetite->preferred_submission_method ?: 'Method not recorded' }} · Last verified {{ $appetite->last_verified_on ? uk_date($appetite->last_verified_on) : 'not recorded' }}</p>
                        <p>Appetite: {{ $appetite->risk_appetite ?: 'Not recorded' }}. Sporting occupations: {{ $appetite->sporting_occupations ?: 'Not recorded' }}. Vehicles: {{ $appetite->vehicle_categories ?: 'Not recorded' }}. Geography: {{ $appetite->geographical_rules ?: 'Not recorded' }}.</p>
                        @if ($appetite->special_instructions)
                            <p>Special arrangements: {{ $appetite->special_instructions }}</p>
                        @endif
                        @if ($canManage)
                            <button class="btn" type="button" data-open="appetite-{{ $appetite->id }}">Edit {{ $appetite->product?->name }} appetite</button>
                        @endif
                    @empty
                        <p class="hint">No product appetite is recorded yet.</p>
                    @endforelse
                    <h3>Contacts</h3>
                    @forelse ($organisation->contacts as $contact)
                        <p>{{ $contact->name }} · {{ $contact->email }}@if ($contact->telephone) · {{ $contact->telephone }}@endif · {{ $contact->status->label() }} · {{ $contact->information_confirmed_on ? uk_date($contact->information_confirmed_on) : 'Not confirmed' }}</p>
                    @empty
                        <p class="hint">No individual contact is recorded.</p>
                    @endforelse
                    @if ($canManage)
                        <button class="btn" type="button" data-open="org-contact-{{ $organisation->id }}">Add contact</button>
                        <button class="btn" type="button" data-open="edit-org-{{ $organisation->id }}">Edit organisation</button>
                    @endif
                </div>
            </div>
        </div>
        @if ($canManage)
            <div @class(['drawer', 'open' => $errors->any() && old('form') === 'org-'.$organisation->id]) id="edit-org-{{ $organisation->id }}">
                <div class="drawer-backdrop" data-close></div>
                <div class="drawer-card is-wide">
                    @include('underwriters.partials.organisation-form', [
                        'action' => route('underwriters.update', $organisation),
                        'organisation' => $organisation,
                        'formKey' => 'org-'.$organisation->id,
                        'title' => 'Edit organisation',
                        'submit' => 'Save organisation',
                    ])
                </div>
            </div>
            <div @class(['drawer', 'open' => $errors->any() && old('form') === 'org-contact-'.$organisation->id]) id="org-contact-{{ $organisation->id }}">
                <div class="drawer-backdrop" data-close></div>
                <div class="drawer-card is-wide">
                    @include('underwriters.partials.contact-form', [
                        'action' => route('underwriters.contacts.store', $organisation),
                        'contact' => null,
                        'formKey' => 'org-contact-'.$organisation->id,
                        'title' => 'Add contact',
                        'submit' => 'Save contact',
                        'returnTab' => 'organisations',
                    ])
                </div>
            </div>
            @foreach ($tab === 'organisations' ? $organisation->contacts : [] as $contact)
                <div @class(['drawer', 'open' => $errors->any() && old('form') === 'contact-'.$contact->id]) id="contact-{{ $contact->id }}">
                    <div class="drawer-backdrop" data-close></div>
                    <div class="drawer-card is-wide">
                        @include('underwriters.partials.contact-form', [
                            'action' => route('underwriters.contacts.update', [$organisation, $contact]),
                            'contact' => $contact,
                            'formKey' => 'contact-'.$contact->id,
                            'title' => 'Edit contact',
                            'submit' => 'Save contact',
                        ])
                    </div>
                </div>
            @endforeach
            @foreach ($organisation->appetites as $appetite)
                <div class="drawer" id="appetite-{{ $appetite->id }}">
                    <div class="drawer-backdrop" data-close></div>
                    <form class="drawer-card is-wide" method="post" action="{{ route('underwriters.appetites.store', $organisation) }}">
                        @csrf
                        <input type="hidden" name="product_id" value="{{ $appetite->product_id }}">
                        <input type="hidden" name="return_tab" value="{{ $tab }}">
                        <input type="hidden" name="return_q" value="{{ $filters['search'] }}">
                        <input type="hidden" name="return_kind" value="{{ $filters['kind'] }}">
                        <input type="hidden" name="return_insurer" value="{{ $filters['insurer'] }}">
                        <input type="hidden" name="return_product" value="{{ $filters['product'] }}">
                        <input type="hidden" name="return_status" value="{{ $filters['status'] }}">
                        <input type="hidden" name="return_per_page" value="{{ request('per_page') }}">
                        <header class="drawer-head"><h2>Edit {{ $appetite->product?->name }} appetite</h2><button class="btn" type="button" data-close>Close</button></header>
                        <div class="drawer-body">
                            <div class="field"><label>Risk appetite</label><textarea name="risk_appetite" rows="3">{{ $appetite->risk_appetite }}</textarea></div>
                            <div class="field"><label>Sporting occupations</label><textarea name="sporting_occupations" rows="2">{{ $appetite->sporting_occupations }}</textarea></div>
                            <div class="field"><label>Vehicle categories</label><textarea name="vehicle_categories" rows="2">{{ $appetite->vehicle_categories }}</textarea></div>
                            <div class="field"><label>Geographic rules</label><textarea name="geographical_rules" rows="2">{{ $appetite->geographical_rules }}</textarea></div>
                            <div class="field"><label>Special instructions</label><textarea name="special_instructions" rows="2">{{ $appetite->special_instructions }}</textarea></div>
                            <div class="uw-fields">
                                <div class="field"><label>Preferred method</label>
                                    <select name="preferred_submission_method" required>
                                        @foreach (['email' => 'Email', 'portal' => 'Portal', 'telephone' => 'Telephone', 'post' => 'Post'] as $value => $label)
                                            <option value="{{ $value }}" @selected($appetite->preferred_submission_method === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field"><label>Last verified</label><input type="date" name="last_verified_on" value="{{ $appetite->last_verified_on?->toDateString() }}"></div>
                            </div>
                        </div>
                        <footer class="drawer-foot">
                            <button class="btn" type="button" data-close>Cancel</button>
                            <button class="btn btn-navy" type="submit">Save appetite</button>
                        </footer>
                    </form>
                </div>
            @endforeach
        @endif
    @endforeach
    @if ($canManage && $tab === 'contacts')
        @foreach ($contacts as $contact)
            @if ($contact->organisation)
                <div @class(['drawer', 'open' => $errors->any() && old('form') === 'contact-'.$contact->id]) id="contact-{{ $contact->id }}">
                    <div class="drawer-backdrop" data-close></div>
                    <div class="drawer-card is-wide">
                        @include('underwriters.partials.contact-form', [
                            'action' => route('underwriters.contacts.update', [$contact->organisation, $contact]),
                            'contact' => $contact,
                            'formKey' => 'contact-'.$contact->id,
                            'title' => 'Edit contact',
                            'submit' => 'Save contact',
                            'returnTab' => 'contacts',
                        ])
                    </div>
                </div>
            @endif
        @endforeach
    @endif
    <script>
        document.querySelectorAll('[data-contact-organisation]').forEach((select) => {
            const form = select.closest('form');
            const apply = () => {
                const action = select.selectedOptions[0]?.dataset.action;
                if (form && action) {
                    form.action = action;
                }
            };
            select.addEventListener('change', apply);
            apply();
        });
    </script>
@endsection
