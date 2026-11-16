@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>Underwriter directory</h1>
            <p>Organisations and individual contacts for {{ $currentBrand->name ?? 'this broker' }}. Recording a contact does not confirm current underwriting authority and does not send email.</p>
        </div>
    </header>
    @if (session('status'))
        <div class="banner" role="status">{{ session('status') }}</div>
    @endif
    <div class="banner">No mailbox is connected. An old email is not treated as current appetite unless a person records the source and confirmation date.</div>

    @if ($canManage)
        <form class="card card-pad" method="post" action="{{ route('underwriters.store') }}">
            @csrf
            <h2>Add an organisation</h2>
            <div class="form-grid">
                <div class="field"><label for="name">Organisation</label><input id="name" name="name" value="{{ old('name') }}" required maxlength="160"></div>
                <div class="field"><label for="kind">Kind</label>
                    <select id="kind" name="kind" required>
                        <option value="insurer" @selected(old('kind') === 'insurer')>Insurer</option>
                        <option value="mga" @selected(old('kind') === 'mga')>MGA</option>
                        <option value="other" @selected(old('kind') === 'other')>Other</option>
                    </select>
                </div>
                <div class="field"><label for="insurer_id">Linked insurer record</label>
                    <select id="insurer_id" name="insurer_id">
                        <option value="">None</option>
                        @foreach ($insurers as $insurer)
                            <option value="{{ $insurer->id }}" @selected(old('insurer_id') === $insurer->id)>{{ $insurer->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field"><label for="product_ids">Products</label>
                    <select id="product_ids" name="product_ids[]" multiple required>
                        @foreach ($products as $product)
                            <option value="{{ $product->id }}" @selected(in_array($product->id, old('product_ids', []), true))>{{ $product->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field"><label for="typical_response_time">Typical response time</label><input id="typical_response_time" name="typical_response_time" value="{{ old('typical_response_time') }}" maxlength="80"></div>
                <div class="field"><label for="preferred_presentation">Preferred presentation</label><input id="preferred_presentation" name="preferred_presentation" value="{{ old('preferred_presentation') }}" maxlength="500"></div>
                <div class="field"><label for="preferred_submission_method">Preferred submission method</label>
                    <select id="preferred_submission_method" name="preferred_submission_method">
                        <option value="email">Email</option>
                        <option value="portal">Portal</option>
                        <option value="telephone">Telephone</option>
                        <option value="post">Post</option>
                    </select>
                </div>
                <div class="field"><label for="information_source">Source of this information</label><input id="information_source" name="information_source" value="{{ old('information_source') }}" required maxlength="500"></div>
                <div class="field"><label for="information_confirmed_on">Last confirmed</label><input id="information_confirmed_on" type="date" name="information_confirmed_on" value="{{ old('information_confirmed_on') }}"></div>
                <div class="field"><label for="status">Status</label>
                    <select id="status" name="status" required>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                </div>
            </div>
            <div class="field"><label for="risk_appetite">Risk appetite</label><textarea id="risk_appetite" name="risk_appetite" rows="3">{{ old('risk_appetite') }}</textarea></div>
            <div class="form-grid">
                <div class="field"><label for="occupations">Occupations considered</label><textarea id="occupations" name="occupations" rows="3">{{ old('occupations') }}</textarea></div>
                <div class="field"><label for="vehicle_categories">Vehicle categories</label><textarea id="vehicle_categories" name="vehicle_categories" rows="3">{{ old('vehicle_categories') }}</textarea></div>
                <div class="field"><label for="geographical_restrictions">Geographical restrictions</label><textarea id="geographical_restrictions" name="geographical_restrictions" rows="3">{{ old('geographical_restrictions') }}</textarea></div>
                <div class="field"><label for="referral_conditions">Referral conditions</label><textarea id="referral_conditions" name="referral_conditions" rows="3">{{ old('referral_conditions') }}</textarea></div>
                <div class="field"><label for="special_arrangements">Special arrangements</label><textarea id="special_arrangements" name="special_arrangements" rows="3">{{ old('special_arrangements') }}</textarea></div>
            </div>
            @if ($errors->any())
                <div class="banner">{{ $errors->first() }}</div>
            @endif
            <button class="btn btn-primary" type="submit">Save organisation</button>
        </form>
    @endif

    @forelse ($organisations as $organisation)
        <section class="card card-pad">
            <h2>{{ $organisation->name }}</h2>
            <p>{{ ucfirst($organisation->kind) }} · {{ $organisation->status->label() }} · {{ $organisation->products->pluck('name')->join(', ') ?: 'No product' }}</p>
            <p>Source: {{ $organisation->information_source }}. Last confirmed: {{ $organisation->information_confirmed_on ? uk_date($organisation->information_confirmed_on) : 'Not confirmed' }}.</p>
            @if ($organisation->risk_appetite)
                <p>{{ $organisation->risk_appetite }}</p>
            @endif
            <h3>Product appetite</h3>
            @forelse ($organisation->appetites as $appetite)
                <p>{{ $appetite->product?->name }} · {{ $appetite->preferred_submission_method ?: 'Method not recorded' }} · Last verified {{ $appetite->last_verified_on ? uk_date($appetite->last_verified_on) : 'not recorded' }}</p>
                <p>Appetite: {{ $appetite->risk_appetite ?: 'Not recorded' }}. Sporting occupations: {{ $appetite->sporting_occupations ?: 'Not recorded' }}. Vehicles: {{ $appetite->vehicle_categories ?: 'Not recorded' }}. Geography: {{ $appetite->geographical_rules ?: 'Not recorded' }}.</p>
                @if ($canManage)
                    <button class="btn" type="button" data-open="appetite-{{ $appetite->id }}">Edit {{ $appetite->product?->name }} appetite</button>
                    <div class="modal" id="appetite-{{ $appetite->id }}">
                        <div class="modal-backdrop" data-close></div>
                        <form class="modal-card modal-wide" method="post" action="{{ route('underwriters.appetites.store', $organisation) }}">
                            @csrf
                            <div class="ops-card-head"><h2>Edit appetite</h2><button class="btn" type="button" data-close>Close</button></div>
                            <input type="hidden" name="product_id" value="{{ $appetite->product_id }}">
                            <div class="field"><label>Risk appetite</label><textarea name="risk_appetite" rows="3">{{ $appetite->risk_appetite }}</textarea></div>
                            <div class="field"><label>Sporting occupations</label><textarea name="sporting_occupations" rows="2">{{ $appetite->sporting_occupations }}</textarea></div>
                            <div class="field"><label>Vehicle categories</label><textarea name="vehicle_categories" rows="2">{{ $appetite->vehicle_categories }}</textarea></div>
                            <div class="field"><label>Geographic rules</label><textarea name="geographical_rules" rows="2">{{ $appetite->geographical_rules }}</textarea></div>
                            <div class="field"><label>Special instructions</label><textarea name="special_instructions" rows="2">{{ $appetite->special_instructions }}</textarea></div>
                            <div class="form-grid">
                                <div class="field"><label>Preferred method</label>
                                    <select name="preferred_submission_method" required>
                                        @foreach (['email' => 'Email', 'portal' => 'Portal', 'telephone' => 'Telephone', 'post' => 'Post'] as $value => $label)
                                            <option value="{{ $value }}" @selected($appetite->preferred_submission_method === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field"><label>Last verified</label><input type="date" name="last_verified_on" value="{{ $appetite->last_verified_on?->toDateString() }}"></div>
                            </div>
                            <button class="btn btn-primary" type="submit">Save appetite</button>
                        </form>
                    </div>
                @endif
            @empty
                <p>No product appetite is recorded yet.</p>
            @endforelse
            <h3>Contacts</h3>
            @forelse ($organisation->contacts as $contact)
                <p>{{ $contact->name }} · {{ $contact->email }}@if ($contact->telephone) · {{ $contact->telephone }}@endif · {{ $contact->status->label() }}</p>
            @empty
                <p>No individual contact is recorded. The organisation is not itself a person.</p>
            @endforelse
            @if ($canManage)
                <form method="post" action="{{ route('underwriters.contacts.store', $organisation) }}">
                    @csrf
                    <div class="form-grid">
                        <div class="field"><label>Contact name</label><input name="name" required maxlength="120"></div>
                        <div class="field"><label>Email</label><input name="email" type="email" required maxlength="160"></div>
                        <div class="field"><label>Telephone</label><input name="telephone" maxlength="40"></div>
                        <div class="field"><label>Source</label><input name="information_source" required maxlength="500"></div>
                        <div class="field"><label>Last confirmed</label><input name="information_confirmed_on" type="date"></div>
                        <div class="field"><label>Status</label>
                            <select name="status" required>
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </div>
                    </div>
                    <button class="btn" type="submit">Add contact</button>
                </form>
            @endif
        </section>
    @empty
        <section class="card card-pad"><p>No underwriter organisation is recorded for this broker.</p></section>
    @endforelse
    {{ $organisations->links() }}
@endsection
