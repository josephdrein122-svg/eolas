@extends('layouts.app')
@section('content')
    @php
        $words = preg_split('/\s+/', trim($customer->display_name)) ?: [];
        $initials = strtoupper(mb_substr($words[0] ?? 'C', 0, 1).mb_substr($words[1] ?? '', 0, 1));
        $quoteLink = route('quotations.new', ['customer' => $customer->id, 'product' => 'private_car']);
        $statusTone = match ($customer->status->value) {
            'active' => 'is-active',
            'prospect' => 'is-pending',
            default => 'is-muted',
        };
    @endphp
    <div class="customer-file">
        <div class="customer-hero">
            <nav class="crumbs" aria-label="Breadcrumb">
                <a href="{{ route('customers.index') }}">Customers</a>
                <span aria-hidden="true">›</span>
                <span>{{ $customer->display_name }}</span>
            </nav>
            <div class="customer-identity">
                <div class="customer-who">
                    <span class="customer-avatar" aria-hidden="true">{{ $initials }}</span>
                    <div>
                        <h1>{{ $customer->display_name }} <x-info-tip>Customer file, including quotations, policies and documents.</x-info-tip></h1>
                        <p class="customer-contact">
                            @if ($customer->email)
                                <a href="mailto:{{ $customer->email }}"><x-line-icon name="mail" />{{ $customer->email }}</a>
                            @endif
                            @if ($customer->phone)
                                <a href="tel:{{ preg_replace('/\s+/', '', $customer->phone) }}"><x-line-icon name="phone" />{{ $customer->phone }}</a>
                            @endif
                        </p>
                        <p class="customer-meta">
                            <span>{{ $customer->reference }}</span>
                            <span>{{ $customer->brand->name }}</span>
                            <span>{{ $customer->type->label() }}</span>
                            <span class="status-pill {{ $statusTone }}">{{ $customer->status->label() }}</span>
                            @foreach ($brokerReferences as $quotation)
                                <span>{{ $quotation->operationalBrokerReference() }}</span>
                            @endforeach
                        </p>
                    </div>
                </div>
                <div class="customer-actions">
                    @can('update', $customer)
                        <a class="btn btn-secondary" href="{{ route('customers.edit', $customer) }}">Edit</a>
                    @endcan
                    @can('create', App\Models\Quotation::class)
                        <a class="btn btn-navy" href="{{ $quoteLink }}"><x-line-icon name="plus" /> New quotation</a>
                    @endcan
                </div>
            </div>
        </div>

        <nav class="customer-tabs" aria-label="Customer sections">
            @foreach (['overview' => 'Overview', 'quotes' => 'Quotes', 'policies' => 'Policies', 'documents' => 'Documents', 'communications' => 'Communications', 'activity' => 'Activity', 'addresses' => 'Addresses', 'people' => 'People', 'notes' => 'Notes', 'tasks' => 'Tasks', 'risks' => 'Risks'] as $key => $label)
                <a href="{{ route('customers.show', ['customer' => $customer, 'tab' => $key]) }}" @class(['is-current' => $tab === $key])>{{ $label }}</a>
            @endforeach
        </nav>

        @if ($tab === 'overview')
            <div class="insight-strip">
                <span class="insight-mark" aria-hidden="true">✦</span>
                <div>
                    <strong>Ask Eòlas</strong>
                    <p>Ask about this customer file. A reply does not change a price, a quote, or a policy.</p>
                </div>
                <details class="insight-details">
                    <summary class="btn">View insight</summary>
                    <div>
                        <p class="sourcing-note">The assistant uses the record on this page. It does not bind cover or contact an insurer.</p>
                        @if ($recentQuotations->isNotEmpty())
                            <p><a href="{{ route('quotations.show', $recentQuotations->first()) }}">Open the latest quotation</a></p>
                        @endif
                    </div>
                </details>
            </div>
            <div class="customer-grid">
                <div class="customer-col">
                    <section class="file-card">
                        <header><h2><x-line-icon name="person" /> Customer details</h2></header>
                        <dl class="detail-rows">
                            <div><dt>Email</dt><dd>@if ($customer->email)<a href="mailto:{{ $customer->email }}">{{ $customer->email }}</a>@else<span class="dash">—</span>@endif</dd></div>
                            <div><dt>Telephone</dt><dd>@if ($customer->phone)<a href="tel:{{ preg_replace('/\s+/', '', $customer->phone) }}">{{ $customer->phone }}</a>@else<span class="dash">—</span>@endif</dd></div>
                            <div><dt>Mobile</dt><dd>@if ($customer->mobile)<a href="tel:{{ preg_replace('/\s+/', '', $customer->mobile) }}">{{ $customer->mobile }}</a>@else<span class="dash">—</span>@endif</dd></div>
                            <div><dt>Date of birth</dt><dd>{{ uk_date($customer->date_of_birth) ?: '—' }}</dd></div>
                            @if ($customer->type->value === 'organisation')
                                <div><dt>Company number</dt><dd>{{ $customer->company_number ?: '—' }}</dd></div>
                            @endif
                            <div><dt>Preferred contact</dt><dd>{{ $customer->preferred_contact ? ucfirst(str_replace('_', ' ', $customer->preferred_contact)) : '—' }}</dd></div>
                        </dl>
                    </section>
                    <section class="file-card">
                        <header><h2>Quick actions</h2></header>
                        <div class="quick-actions">
                            @can('create', App\Models\Quotation::class)
                                <a class="is-primary" href="{{ $quoteLink }}"><x-line-icon name="plus" /> New quotation <x-line-icon name="chevron" /></a>
                            @endcan
                            <a href="{{ route('customers.show', ['customer' => $customer, 'tab' => 'quotes']) }}"><x-line-icon name="document" /> View quotations <x-line-icon name="chevron" /></a>
                            <a href="{{ route('customers.show', ['customer' => $customer, 'tab' => 'policies']) }}"><x-line-icon name="shield" /> View policies <x-line-icon name="chevron" /></a>
                            @can('create', App\Models\Task::class)
                                <a href="{{ route('tasks.create', ['customer' => $customer->id]) }}"><x-line-icon name="check" /> Add task <x-line-icon name="chevron" /></a>
                            @endcan
                            <a href="{{ route('customers.show', ['customer' => $customer, 'tab' => 'notes']) }}#note-form"><x-line-icon name="note" /> Add note <x-line-icon name="chevron" /></a>
                        </div>
                    </section>
                </div>
                <div class="customer-col">
                    <section class="file-card kpi-card">
                        <div>
                            <x-line-icon name="shield" />
                            <strong>{{ $activePolicies->count() }}</strong>
                            <span>Policies</span>
                            <small>Active</small>
                        </div>
                        <div>
                            <x-line-icon name="document" />
                            <strong>{{ $quotationCount }}</strong>
                            <span>Quotations</span>
                            <small>Total</small>
                        </div>
                        <div>
                            <x-line-icon name="check" />
                            <strong>{{ $openTaskCount }}</strong>
                            <span>Tasks</span>
                            <small>Open</small>
                        </div>
                    </section>
                    <section class="file-card">
                        <header><h2><x-line-icon name="shield" /> Active policies</h2><a href="{{ route('customers.show', ['customer' => $customer, 'tab' => 'policies']) }}">View all</a></header>
                        @if ($activePolicies->isEmpty())
                            <p class="file-empty">No active policies.</p>
                        @else
                            <div class="table-wrap"><table class="file-table">
                                <thead><tr><th>Policy</th><th>Product</th><th>Insurer</th><th>Status</th><th>Renewal</th></tr></thead>
                                <tbody>
                                @foreach ($activePolicies as $policy)
                                    <tr>
                                        <td><a href="{{ route('policies.show', $policy) }}">{{ $policy->policy_number }}</a></td>
                                        <td>{{ $policy->product?->name ?: '—' }}</td>
                                        <td>{{ $policy->insurer?->name ?: '—' }}</td>
                                        <td><span class="status-pill is-active">{{ $policy->status->label() }}</span></td>
                                        <td>{{ uk_date($policy->renewal_date ?: $policy->expiry_date) ?: '—' }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table></div>
                        @endif
                    </section>
                    @if ($recordedPolicies->isNotEmpty())
                        <section class="file-card">
                            <header><h2>Recorded policies</h2><a href="{{ route('customers.show', ['customer' => $customer, 'tab' => 'policies']) }}">View all</a></header>
                            <div class="table-wrap"><table class="file-table">
                                <thead><tr><th>Policy</th><th>Product</th><th>Insurer</th><th>Status</th></tr></thead>
                                <tbody>
                                @foreach ($recordedPolicies as $policy)
                                    <tr>
                                        <td><a href="{{ route('policies.show', $policy) }}">{{ $policy->policy_number }}</a></td>
                                        <td>{{ $policy->product?->name ?: '—' }}</td>
                                        <td>{{ $policy->insurer?->name ?: '—' }}</td>
                                        <td><span class="status-pill is-pending">{{ $policy->status->label() }}</span></td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table></div>
                        </section>
                    @endif
                    <section class="file-card">
                        <header><h2>Previous policies</h2><a href="{{ route('customers.show', ['customer' => $customer, 'tab' => 'policies']) }}">View all</a></header>
                        @if ($previousPolicies->isEmpty())
                            <p class="file-empty">No expired, cancelled or lapsed policies.</p>
                        @else
                            <div class="table-wrap"><table class="file-table">
                                <thead><tr><th>Policy</th><th>Product</th><th>Status</th><th>Expired</th></tr></thead>
                                <tbody>
                                @foreach ($previousPolicies as $policy)
                                    <tr>
                                        <td><a href="{{ route('policies.show', $policy) }}">{{ $policy->policy_number }}</a></td>
                                        <td>{{ $policy->product?->name ?: '—' }}</td>
                                        <td><span class="status-pill is-muted">{{ $policy->status->label() }}</span></td>
                                        <td>{{ uk_date($policy->expiry_date) ?: '—' }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table></div>
                        @endif
                    </section>
                    <section class="file-card">
                        <header><h2><x-line-icon name="document" /> Quotations</h2><a href="{{ route('customers.show', ['customer' => $customer, 'tab' => 'quotes']) }}">View all</a></header>
                        @if ($recentQuotations->isEmpty())
                            <p class="file-empty">No quotations on this file.</p>
                        @else
                            <div class="table-wrap"><table class="file-table">
                                <thead><tr><th>Quotation</th><th>Product</th><th>Status</th><th>Updated</th></tr></thead>
                                <tbody>
                                @foreach ($recentQuotations as $quotation)
                                    <tr>
                                        <td><a href="{{ route('quotations.show', $quotation) }}">{{ $quotation->reference }}</a></td>
                                        <td>{{ $quotation->product?->name ?: '—' }}</td>
                                        <td><span @class(['status-pill', 'is-muted' => in_array($quotation->status->value, ['draft', 'expired'], true), 'is-pending' => $quotation->status->value === 'quoted', 'is-referred' => $quotation->status->value === 'referred', 'is-declined' => $quotation->status->value === 'declined', 'is-active' => in_array($quotation->status->value, ['accepted', 'converted'], true)])>{{ $quotation->status->label() }}</span></td>
                                        <td>{{ uk_datetime($quotation->updated_at) }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table></div>
                        @endif
                    </section>
                </div>
                <div class="customer-col">
                    <section class="file-card">
                        <header><h2><x-line-icon name="activity" /> Recent activity</h2><a href="{{ route('customers.show', ['customer' => $customer, 'tab' => 'activity']) }}">View all</a></header>
                        @if ($recentActivity->isEmpty())
                            <p class="file-empty">No recent activity.</p>
                        @else
                            <ol class="activity-list">
                                @foreach ($recentActivity as $activity)
                                    <li>
                                        <span class="activity-dot" aria-hidden="true"></span>
                                        <div>
                                            <strong>{{ $activity->description ?: str_replace(['.', '_'], ' ', $activity->event) }}</strong>
                                            <small>{{ uk_datetime($activity->occurred_at) }}</small>
                                        </div>
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </section>
                    <section class="file-card">
                        <header><h2><x-line-icon name="note" /> Notes</h2><a href="{{ route('customers.show', ['customer' => $customer, 'tab' => 'notes']) }}#note-form">Add note</a></header>
                        @forelse ($recentNotes as $note)
                            <article class="note-preview">
                                <p>{{ $note->body }}</p>
                                <small>{{ $note->author?->name ?: 'Eòlas' }} · {{ uk_datetime($note->created_at) }}</small>
                            </article>
                        @empty
                            <p class="file-empty">No notes recorded.</p>
                        @endforelse
                    </section>
                </div>
            </div>
        @elseif ($tab === 'addresses')
            <div class="customer-split">
                <section class="file-card">
                    <header><h2>Addresses</h2></header>
                    @forelse ($customer->addresses as $address)
                        <article class="address-card">
                            <p>{{ $address->line_1 }}@if ($address->line_2), {{ $address->line_2 }}@endif<br>{{ $address->city }} {{ $address->county }}<br>{{ $address->postcode }}</p>
                            <span class="status-pill is-muted">{{ ucfirst($address->type) }}</span>
                        </article>
                    @empty
                        <p class="file-empty">No addresses recorded.</p>
                    @endforelse
                </section>
                @can('update', $customer)
                    <form class="file-card" method="post" action="{{ route('customers.addresses.store', $customer) }}">
                        @csrf
                        <header><h2>Add address</h2></header>
                        <div class="field"><label for="line_1">Line 1</label><input id="line_1" name="line_1" value="{{ old('line_1') }}" required></div>
                        <div class="field"><label for="line_2">Line 2</label><input id="line_2" name="line_2" value="{{ old('line_2') }}"></div>
                        <div class="form-grid">
                            <div class="field"><label for="city">City</label><input id="city" name="city" value="{{ old('city') }}"></div>
                            <div class="field"><label for="county">County</label><input id="county" name="county" value="{{ old('county') }}"></div>
                            <div class="field"><label for="postcode">Postcode</label><input id="postcode" name="postcode" value="{{ old('postcode') }}"></div>
                            <div class="field"><label for="country">Country</label><input id="country" name="country" value="{{ old('country', 'GB') }}"></div>
                        </div>
                        <div class="field"><label for="type">Type</label><select id="type" name="type"><option value="correspondence">Correspondence</option><option value="home">Home</option><option value="risk">Risk</option><option value="trading">Trading</option></select></div>
                        <button class="btn btn-navy" type="submit">Save address</button>
                    </form>
                @endcan
            </div>
        @elseif ($tab === 'people')
            <div class="customer-split">
                <section class="file-card">
                    <header><h2>People and organisations</h2></header>
                    @php $links = $customer->type->value === 'organisation' ? $customer->organisationLinks : $customer->individualLinks; @endphp
                    @forelse ($links as $link)
                        @php $related = $customer->type->value === 'organisation' ? $link->individual : $link->organisation; @endphp
                        <article class="address-card">
                            <p><a href="{{ route('customers.show', $related) }}">{{ $related->display_name }}</a><br><span class="muted">{{ ucfirst(str_replace('_', ' ', $link->relationship)) }}</span></p>
                        </article>
                    @empty
                        <p class="file-empty">No linked people or organisations.</p>
                    @endforelse
                </section>
                @can('update', $customer)
                    <form class="file-card" method="post" action="{{ route('customers.relationships.store', $customer) }}">
                        @csrf
                        <header><h2>Link a record</h2></header>
                        @if ($customer->type->value === 'organisation')
                            <div class="field"><label for="individual_id">Individual</label><select id="individual_id" name="individual_id" required>@foreach ($individuals as $individual)<option value="{{ $individual->id }}" @selected(old('individual_id') === $individual->id)>{{ $individual->display_name }}</option>@endforeach</select></div>
                        @else
                            <div class="field"><label for="organisation_id">Organisation</label><select id="organisation_id" name="organisation_id" required>@foreach ($organisations as $organisation)<option value="{{ $organisation->id }}" @selected(old('organisation_id') === $organisation->id)>{{ $organisation->display_name }}</option>@endforeach</select></div>
                        @endif
                        <div class="field"><label for="relationship_type">Relationship</label><select id="relationship_type" name="relationship_type"><option value="employee">Employee</option><option value="director">Director</option><option value="contact">Contact</option><option value="driver">Driver</option><option value="proprietor">Proprietor</option><option value="other">Other</option></select></div>
                        <button class="btn btn-navy" type="submit">Link</button>
                    </form>
                @endcan
            </div>
        @elseif ($tab === 'notes')
            @include('partials.notes-desk', [
                'notes' => $customerNotes,
                'authors' => $noteAuthors,
                'action' => route('customers.notes.store', $customer),
                'placeholder' => 'Write a note for '.($customer->display_name ?: 'this customer').'...',
                'canWrite' => auth()->user()->can('update', $customer),
                'followUp' => true,
            ])
        @elseif ($tab === 'tasks')
            <section class="file-card">
                <header><h2>Tasks</h2>@can('create', App\Models\Task::class)<a class="btn btn-navy" href="{{ route('tasks.create', ['customer' => $customer->id]) }}">Add task</a>@endcan</header>
                @include('partials.task-table', ['tasks' => $records])
                {{ $records->links() }}
            </section>
        @elseif ($tab === 'quotes')
            <section class="file-card">
                <header>
                    <h2>Quotes</h2>
                    @can('create', App\Models\Quotation::class)
                        <a class="btn btn-navy" href="{{ $quoteLink }}"><x-line-icon name="plus" /> New quotation</a>
                    @endcan
                </header>
                <form class="filters" method="get">
                    <input type="hidden" name="tab" value="quotes">
                    <input name="q" value="{{ request('q') }}" placeholder="Quote reference" aria-label="Search quotations">
                    <select name="status" aria-label="Quotation status">
                        <option value="">All statuses</option>
                        @foreach (App\Enums\QuoteStatus::cases() as $status)
                            <option value="{{ $status->value }}" @selected(request('status') === $status->value)>{{ $status->label() }}</option>
                        @endforeach
                    </select>
                    <button class="btn btn-secondary" type="submit">Filter</button>
                </form>
                @if ($previewQuotation)
                    @php
                        $answers = $previewQuotation->latestVersion?->proposal_data['motor_risk']['values'] ?? [];
                        $answerLabels = ['registration' => 'Registration', 'make' => 'Make', 'model' => 'Model', 'year' => 'Year', 'postcode' => 'Postcode', 'address_line_1' => 'Address', 'city' => 'Town', 'date_of_birth' => 'Date of birth', 'sporting_profession' => 'Sporting profession', 'team_club' => 'Team / club', 'inception_date' => 'Cover start', 'ncb_years' => 'No-claims years', 'private_mileage' => 'Private mileage', 'business_mileage' => 'Business mileage', 'cover' => 'Cover'];
                        if (($answers['sporting_profession'] ?? '') === 'other' && filled($answers['sporting_profession_other'] ?? null)) {
                            $answers['sporting_profession'] = $answers['sporting_profession_other'];
                        }
                    @endphp
                    <article class="quote-preview">
                        <header>
                            <h3>{{ $previewQuotation->reference }} · {{ $previewQuotation->product?->name ?: 'Quotation' }}</h3>
                            <a href="{{ route('quotations.show', $previewQuotation) }}">Open overview</a>
                        </header>
                        @php $shown = false; @endphp
                        <dl class="detail-rows">
                            @foreach ($answerLabels as $key => $label)
                                @if (filled($answers[$key] ?? null) && ! is_array($answers[$key]))
                                    @php $shown = true; @endphp
                                    <div><dt>{{ $label }}</dt><dd>{{ $answers[$key] }}</dd></div>
                                @endif
                            @endforeach
                        </dl>
                        @unless ($shown)
                            <p class="file-empty">No proposal answers are stored on this quotation yet.</p>
                        @endunless
                    </article>
                @endif
                <div class="table-wrap"><table class="file-table">
                    <thead><tr><th>Quotation</th><th>Product</th><th>Source</th><th>Status</th><th>On the file</th><th>Updated</th><th></th></tr></thead>
                    <tbody>
                    @forelse ($records as $quotation)
                        <tr>
                            <td><a href="{{ route('quotations.show', $quotation) }}">{{ $quotation->reference }}</a></td>
                            <td>{{ $quotation->product?->name ?: '—' }}</td>
                            <td>{{ $quotation->source === 'gap_website' ? 'GAP website' : ($quotation->source === 'wedding_website' ? 'Wedding website' : 'Eòlas') }}</td>
                            <td><span class="status-pill is-muted">{{ $quotation->status->label() }}</span></td>
                            <td>{{ $quotation->policy_exists ? 'Policy recorded' : 'Quote only' }}</td>
                            <td>{{ uk_datetime($quotation->updated_at) }}</td>
                            <td class="row-actions">
                                <a href="{{ route('quotations.show', $quotation) }}"><x-line-icon name="open" /> Overview</a>
                                <a href="{{ route('customers.show', ['customer' => $customer, 'tab' => 'quotes', 'preview' => $quotation->id]) }}"><x-line-icon name="document" /> Preview</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No quotations for this customer.</td></tr>
                    @endforelse
                    </tbody>
                </table></div>
                {{ $records->links() }}
            </section>
        @elseif ($tab === 'policies')
            <section class="file-card">
                <header>
                    <h2>Policies</h2>
                    <span class="header-actions">
                        @can('create', App\Models\Quotation::class)
                            <a class="btn btn-secondary" href="{{ $quoteLink }}">New quotation</a>
                        @endcan
                        @can('create', App\Models\InsurancePolicy::class)
                            <a class="btn btn-navy" href="{{ route('policies.create', ['customer' => $customer->id]) }}">Add a policy</a>
                        @endcan
                    </span>
                </header>
                <p class="muted">A customer can hold more than one product. Adding a home policy does not replace a car policy already on the file. A quote stays in Quotes until a policy is recorded from it.</p>
                <form class="filters" method="get">
                    <input type="hidden" name="tab" value="policies">
                    <select name="status" aria-label="Policy status">
                        <option value="">All statuses</option>
                        @foreach (App\Enums\PolicyStatus::cases() as $status)
                            <option value="{{ $status->value }}" @selected(request('status') === $status->value)>{{ $status->label() }}</option>
                        @endforeach
                    </select>
                    <button class="btn btn-secondary" type="submit">Filter</button>
                </form>
                <div class="table-wrap"><table class="file-table">
                    <thead><tr><th>Policy</th><th>Product</th><th>Insurer</th><th>Status</th><th>Inception</th><th>Expiry</th></tr></thead>
                    <tbody>
                    @forelse ($records as $policy)
                        <tr>
                            <td><a href="{{ route('policies.show', $policy) }}">{{ $policy->policy_number }}</a></td>
                            <td>{{ $policy->product?->name ?: '—' }}</td>
                            <td>{{ $policy->insurer?->name ?: '—' }}</td>
                            <td><span class="status-pill is-muted">{{ $policy->status->label() }}</span></td>
                            <td>{{ uk_date($policy->inception_date) ?: '—' }}</td>
                            <td>{{ uk_date($policy->expiry_date) ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty">No policies on this file.</td></tr>
                    @endforelse
                    </tbody>
                </table></div>
                {{ $records->links() }}
            </section>
        @elseif ($tab === 'risks')
            <div class="customer-split">
                <section class="file-card">
                    <header><h2>Vehicles</h2></header>
                    @forelse ($customer->vehicles as $vehicle)
                        <article class="address-card"><p><strong>{{ $vehicle->registration ?: 'Unregistered' }}</strong><br>{{ $vehicle->make }} {{ $vehicle->model }} {{ $vehicle->year }}</p></article>
                    @empty
                        <p class="file-empty">No vehicles recorded.</p>
                    @endforelse
                    @can('update', $customer)
                        <form method="post" action="{{ route('customers.vehicles.store', $customer) }}">
                            @csrf
                            <div class="form-grid">
                                <div class="field"><label for="registration">Registration</label><input id="registration" name="registration"></div>
                                <div class="field"><label for="make">Make</label><input id="make" name="make"></div>
                                <div class="field"><label for="model">Model</label><input id="model" name="model"></div>
                                <div class="field"><label for="year">Year</label><input id="year" name="year" inputmode="numeric"></div>
                            </div>
                            <button class="btn btn-secondary" type="submit">Add vehicle</button>
                        </form>
                    @endcan
                </section>
                <section class="file-card">
                    <header><h2>Properties</h2></header>
                    @forelse ($customer->properties as $property)
                        <article class="address-card"><p>{{ $property->line_1 }}, {{ $property->city }} {{ $property->postcode }}</p></article>
                    @empty
                        <p class="file-empty">No properties recorded.</p>
                    @endforelse
                    @can('update', $customer)
                        <form method="post" action="{{ route('customers.properties.store', $customer) }}">
                            @csrf
                            <div class="field"><label for="property_line_1">Line 1</label><input id="property_line_1" name="line_1" required></div>
                            <div class="form-grid">
                                <div class="field"><label for="property_city">City</label><input id="property_city" name="city"></div>
                                <div class="field"><label for="property_postcode">Postcode</label><input id="property_postcode" name="postcode"></div>
                            </div>
                            <button class="btn btn-secondary" type="submit">Add property</button>
                        </form>
                    @endcan
                </section>
            </div>
        @elseif ($tab === 'documents')
            @include('documents.partials.desk', [
                'intro' => 'Upload, view and manage documents for this customer.',
                'action' => route('documents.store'),
                'hidden' => ['customer_id' => $customer->id],
                'documents' => $records,
                'requirements' => $documentRequirements,
            ])
        @elseif ($tab === 'communications')
            <section class="file-card">
                <header><h2>Communications</h2></header>
                <p class="file-empty">No emails or calls are stored for this customer.</p>
            </section>
        @else
            <section class="file-card">
                <header><h2>Activity</h2></header>
                <ol class="activity-list">
                    @forelse ($records as $activity)
                        <li>
                            <span class="activity-dot" aria-hidden="true"></span>
                            <div>
                                <strong>{{ $activity->description }}</strong>
                                <small>{{ uk_datetime($activity->occurred_at) }} · {{ $activity->causer?->name ?: 'System' }}</small>
                            </div>
                        </li>
                    @empty
                        <li><div><strong>No activity recorded.</strong></div></li>
                    @endforelse
                </ol>
                {{ $records?->links() }}
            </section>
        @endif
    </div>
@endsection
