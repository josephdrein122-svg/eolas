@extends('layouts.app')
@section('content')
    <header class="card card-pad record-header">
        <div>
            <h1>{{ $customer->display_name }}</h1>
            <p>{{ $customer->email ?: 'No email' }} · {{ $customer->phone ?: $customer->mobile ?: 'No telephone' }}</p>
            <p class="muted">{{ $customer->reference }} · {{ $customer->brand?->name }} · {{ $customer->type->label() }} · {{ $customer->status->label() }}</p>
        </div>
        <div class="actions">
            @can('update', $customer)
                <a class="btn btn-secondary" href="{{ route('customers.edit', $customer) }}">Edit</a>
            @endcan
            @can('create', App\Models\Quotation::class)
                <a class="btn btn-primary" href="{{ route('quotations.new', ['customer' => $customer->id, 'product' => 'private_car']) }}">New quotation</a>
            @endcan
        </div>
    </header>
    <nav class="tabs" aria-label="Customer sections">
        @foreach (['overview' => 'Overview', 'quotes' => 'Quotes', 'policies' => 'Policies', 'documents' => 'Documents', 'communications' => 'Communications', 'activity' => 'Activity', 'addresses' => 'Addresses', 'people' => 'People', 'notes' => 'Notes', 'tasks' => 'Tasks', 'risks' => 'Risks'] as $key => $label)
            <a href="{{ route('customers.show', ['customer' => $customer, 'tab' => $key]) }}" @class(['active' => $tab === $key])>{{ $label }}</a>
        @endforeach
    </nav>
    @if ($tab === 'overview')
    @include('sales-coach.panel')
    <section class="tab-panel active card card-pad">
        <div class="grid grid-2">
            <div>
                <p><strong>Email</strong><br>{{ $customer->email ?: '—' }}</p>
                <p><strong>Telephone</strong><br>{{ $customer->phone ?: '—' }}</p>
                <p><strong>Mobile</strong><br>{{ $customer->mobile ?: '—' }}</p>
            </div>
            <div>
                <p><strong>Company number</strong><br>{{ $customer->company_number ?: '—' }}</p>
                <p><strong>Date of birth</strong><br>{{ uk_date($customer->date_of_birth) }}</p>
                <p><strong>Preferred contact</strong><br>{{ $customer->preferred_contact ?: '—' }}</p>
            </div>
        </div>
    </section>
    <section class="card card-pad" style="margin-top:16px">
        <div class="actions">
            @can('create', App\Models\Quotation::class)
                <a class="btn btn-primary" href="{{ route('quotations.new', ['customer' => $customer->id, 'product' => 'private_car']) }}">New quotation</a>
            @endcan
            <a class="btn btn-secondary" href="{{ route('customers.show', ['customer' => $customer, 'tab' => 'policies']) }}">View policies</a>
            <a class="btn btn-secondary" href="{{ route('customers.show', ['customer' => $customer, 'tab' => 'quotes']) }}">View quotations</a>
        </div>
        <p class="hint">A new quotation stays with {{ $customer->display_name }}.</p>
        <h2>Active policies</h2>
        @include('customers.partials.policy-rows', ['policies' => $activePolicies, 'empty' => 'No active policies.'])
        <h2>Recorded policies</h2>
        @include('customers.partials.policy-rows', ['policies' => $recordedPolicies, 'empty' => 'No pending customer-file records.'])
        <h2>Previous policies</h2>
        @include('customers.partials.policy-rows', ['policies' => $previousPolicies, 'empty' => 'No expired, cancelled or lapsed policies.'])
        <h2>Quotations</h2>
        <div class="table-wrap"><table><tbody>
            @forelse ($recentQuotations as $quotation)
                <tr>
                    <td><a href="{{ route('quotations.show', $quotation) }}">{{ $quotation->reference }}</a></td>
                    <td>{{ $quotation->product?->name }}</td>
                    <td>{{ $quotation->status->label() }}</td>
                </tr>
            @empty
                <tr><td class="empty">No quotations yet.</td></tr>
            @endforelse
        </tbody></table></div>
    </section>
    @elseif ($tab === 'addresses')
    <section class="tab-panel active card card-pad">
        @forelse ($customer->addresses as $address)
            <p>{{ $address->line_1 }}@if($address->line_2), {{ $address->line_2 }}@endif, {{ $address->city }} {{ $address->postcode }} @if($address->is_primary)<span class="badge">Primary</span>@endif</p>
        @empty
            <p class="muted">No addresses yet.</p>
        @endforelse
        @can('update', $customer)
            <form method="post" action="{{ route('customers.addresses.store', $customer) }}">
                @csrf
                <x-address-lookup postcode="postcode" line1="line_1" line2="line_2" town="city" />
                <div class="form-grid">
                    <div class="field"><label>Type</label><select name="type"><option>correspondence</option><option>home</option><option>trading</option><option>registered</option><option>risk</option></select></div>
                    <div class="field"><label>Line 1</label><input name="line_1" required></div>
                    <div class="field"><label>Line 2</label><input name="line_2"></div>
                    <div class="field"><label>Town or city</label><input name="city"></div>
                    <div class="field"><label>Postcode</label><input name="postcode"></div>
                </div>
                <label><input type="checkbox" name="is_primary" value="1"> Primary address</label>
                <button class="btn btn-secondary" type="submit">Add address</button>
            </form>
        @endcan
    </section>
    @elseif ($tab === 'people')
    <section class="tab-panel active card card-pad">
        <h2>Linked people</h2>
        @foreach ($customer->organisationLinks as $link)
            <p><a href="{{ route('customers.show', $link->individual) }}">{{ $link->individual->display_name }}</a> · {{ $link->relationship_type }} @if($link->job_title) · {{ $link->job_title }} @endif</p>
        @endforeach
        @foreach ($customer->individualLinks as $link)
            <p>Linked to <a href="{{ route('customers.show', $link->organisation) }}">{{ $link->organisation->display_name }}</a> · {{ $link->relationship_type }}</p>
        @endforeach
        @if ($customer->type->value === 'organisation')
            @can('update', $customer)
                <form method="post" action="{{ route('customers.relationships.store', $customer) }}">
                    @csrf
                    <div class="form-grid">
                        <div class="field"><label>Person</label><select name="individual_id">@foreach ($individuals as $person)<option value="{{ $person->id }}">{{ $person->display_name }}</option>@endforeach</select></div>
                        <div class="field"><label>Relationship</label><select name="relationship_type"><option value="director">Director</option><option value="employee">Employee</option><option value="contact">Contact</option><option value="proprietor">Proprietor</option><option value="other">Other</option></select></div>
                        <div class="field"><label>Job title</label><input name="job_title"></div>
                    </div>
                    <label><input type="checkbox" name="is_primary_contact" value="1"> Primary contact</label>
                    <button class="btn btn-secondary" type="submit">Link person</button>
                </form>
            @endcan
        @endif
    </section>
    @elseif ($tab === 'notes')
    <section class="tab-panel active card card-pad">
        @forelse ($customer->notes as $note)
            <article><p>{{ $note->body }}</p><p class="muted">{{ $note->author?->name }} · {{ uk_datetime($note->created_at) }}</p></article>
        @empty
            <p class="muted">No notes yet.</p>
        @endforelse
        @can('update', $customer)
            <form method="post" action="{{ route('customers.notes.store', $customer) }}">
                @csrf
                <div class="field"><label for="body">Note</label><textarea id="body" name="body" rows="4" required></textarea></div>
                <label><input type="checkbox" name="follow_up" value="1" @checked(old('follow_up'))> Also create a follow-up task</label>
                <div class="form-grid">
                    <div class="field"><label for="follow_up_title">Task</label><input id="follow_up_title" name="follow_up_title" value="{{ old('follow_up_title') }}" maxlength="160" placeholder="Call customer tomorrow regarding renewal"></div>
                    <div class="field"><label for="follow_up_due">Due</label><input id="follow_up_due" type="datetime-local" name="follow_up_due" value="{{ old('follow_up_due') }}"></div>
                </div>
                <button class="btn btn-secondary" type="submit">Add note</button>
            </form>
        @endcan
    </section>
    @elseif ($tab === 'tasks')
    <section class="tab-panel active">@include('partials.task-table', ['tasks' => $records]){{ $records->links() }}</section>
    @elseif ($tab === 'quotes')
    <section class="tab-panel active card"><div class="table-wrap"><table><tbody>
        @forelse ($records as $quotation)
            <tr>
                <td><a href="{{ route('quotations.show', $quotation) }}">{{ $quotation->reference }}</a></td>
                <td>{{ $quotation->product->name }}</td>
                <td>{{ $quotation->status->label() }}</td>
                <td>{{ $quotation->source === 'gap_website' ? 'GAP website' : ($quotation->source === 'wedding_website' ? 'Wedding website' : 'Eòlas') }}</td>
                <td>{{ $quotation->payment_status?->label() ?? '—' }}</td>
            </tr>
        @empty
            <tr><td class="empty">No quotations yet.</td></tr>
        @endforelse
    </tbody></table></div>{{ $records->links() }}</section>
    @elseif ($tab === 'policies')
    <section class="tab-panel active card"><div class="table-wrap"><table><tbody>
        @forelse ($records as $policy)
            <tr>
                <td><a href="{{ route('policies.show', $policy) }}">{{ $policy->policy_number }}</a></td>
                <td>{{ $policy->product->name }}</td>
                <td>{{ $policy->insurer?->name ?: 'Not recorded' }}</td>
                <td>{{ uk_date($policy->inception_date) }}</td>
                <td>{{ uk_date($policy->expiry_date) }}</td>
                <td>{{ $policy->status->label() }}</td>
            </tr>
        @empty
            <tr><td class="empty">No policies yet.</td></tr>
        @endforelse
    </tbody></table></div>{{ $records->links() }}</section>
    @elseif ($tab === 'risks')
    <section class="tab-panel active card card-pad">
        <h2>Vehicles</h2>
        @forelse ($customer->vehicles as $vehicle)
            <p>{{ $vehicle->registration }} · {{ $vehicle->make }} {{ $vehicle->model }}</p>
        @empty
            <p class="muted">No vehicles.</p>
        @endforelse
        <h2>Properties</h2>
        @forelse ($customer->properties as $property)
            <p>{{ $property->line_1 }}, {{ $property->postcode }}</p>
        @empty
            <p class="muted">No properties.</p>
        @endforelse
        @can('update', $customer)
            <form method="post" action="{{ route('customers.vehicles.store', $customer) }}">
                @csrf
                <div class="form-grid">
                    <div class="field"><label>Registration</label><input name="registration"></div>
                    <div class="field"><label>Make</label><input name="make"></div>
                    <div class="field"><label>Model</label><input name="model"></div>
                </div>
                <button class="btn btn-secondary" type="submit">Add vehicle</button>
            </form>
            <form method="post" action="{{ route('customers.properties.store', $customer) }}">
                @csrf
                <x-address-lookup postcode="postcode" line1="line_1" line2="line_2" town="city" />
                <div class="form-grid">
                    <div class="field"><label>Address</label><input name="line_1" required></div>
                    <div class="field"><label>Address line 2</label><input name="line_2"></div>
                    <div class="field"><label>Town or city</label><input name="city"></div>
                    <div class="field"><label>Postcode</label><input name="postcode"></div>
                    <div class="field"><label>Type</label><input name="property_type"></div>
                </div>
                <button class="btn btn-secondary" type="submit">Add property</button>
            </form>
        @endcan
    </section>
    @elseif ($tab === 'documents')
    <section class="tab-panel active card"><div class="table-wrap"><table><tbody>
        @forelse ($records as $document)
            <tr><td>{{ $document->name }}</td><td><a href="{{ route('documents.download', $document) }}">Download</a></td></tr>
        @empty
            <tr><td class="empty">No documents yet.</td></tr>
        @endforelse
    </tbody></table></div>{{ $records->links() }}</section>
    @elseif ($tab === 'communications')
    <section class="tab-panel active card card-pad">
        <p class="empty-state">No communications recorded for this customer.</p>
    </section>
    @elseif ($tab === 'activity')
    <section class="tab-panel active card card-pad">
        <ul class="timeline">
            @forelse ($records as $activity)
                <li><strong>{{ $activity->description }}</strong><div class="muted">{{ uk_datetime($activity->occurred_at) }} · {{ $activity->causer?->name ?? 'System' }}</div></li>
            @empty
                <li>No activity yet.</li>
            @endforelse
        </ul>
        {{ $records->links() }}
    </section>
    @endif
@endsection
