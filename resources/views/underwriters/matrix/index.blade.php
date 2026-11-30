@extends('layouts.app')
@section('content')
    @php
        $query = request()->except(['page', 'panel']);
    @endphp
    <div class="uw">
        <header class="home-hero">
            <div>
                <p class="home-kicker">Insurers &amp; underwriters</p>
                <h1>Insurer matrix <x-info-tip>Schemes, appetite and approval status for this broker. Changing a scheme does not send a quotation.</x-info-tip></h1>
                <p>Manage insurer schemes, appetite and approval status for {{ $currentBrand->name ?? 'this broker' }}.</p>
                <p class="uw-pills">
                    <span>{{ $summary['total'] }} schemes</span>
                    <span>{{ $summary['active'] }} active</span>
                    <span>{{ $summary['review'] }} need review</span>
                    <span>{{ $summary['approved'] }} approved</span>
                </p>
            </div>
            <div class="uw-actions">
                <a class="uw-outline" href="{{ route('underwriters.index') }}">
                    <svg class="line-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h10" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
                    Underwriter directory
                </a>
                @if ($canManage)
                    <button class="home-new" type="button" data-open="add-scheme">
                        <svg class="line-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
                        Add scheme
                    </button>
                @endif
            </div>
        </header>
        @if (session('status'))
            <div class="banner" role="status">{{ session('status') }}</div>
        @endif

        <nav class="customer-tabs" aria-label="Matrix">
            <a @class(['is-current' => $panel === 'schemes']) href="{{ route('underwriters.matrix.index', $query) }}">Schemes</a>
            <a @class(['is-current' => $panel === 'reference']) href="{{ route('underwriters.matrix.index', array_merge($query, ['panel' => 'reference'])) }}">Reference data</a>
        </nav>

        @if ($panel === 'schemes')
            <form class="uw-filters" method="get" action="{{ route('underwriters.matrix.index') }}">
                <label class="uw-search"><span class="sr-only">Search insurer or scheme</span><input id="q" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Search insurer or scheme" maxlength="160"></label>
                <select id="product" name="product" aria-label="Product">
                    <option value="">All products</option>
                    <option value="private_car" @selected($filters['product'] === 'private_car')>Private Car</option>
                </select>
                <select id="status" name="status" aria-label="Status">
                    <option value="">All statuses</option>
                    <option value="active" @selected($filters['status'] === 'active')>Active</option>
                    <option value="inactive" @selected($filters['status'] === 'inactive')>Inactive</option>
                </select>
                <select id="review" name="review" aria-label="Review">
                    <option value="">All reviews</option>
                    <option value="pending_review" @selected($filters['review'] === 'pending_review')>Needs review</option>
                    <option value="approved" @selected($filters['review'] === 'approved')>Approved</option>
                </select>
                <select name="per_page" aria-label="Rows">
                    @foreach (\App\Support\PageSize::options() as $size)
                        <option value="{{ $size }}" @selected((int) request('per_page', 10) === $size)>{{ $size }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                <a href="{{ route('underwriters.matrix.index') }}">Clear filters</a>
            </form>
            <div class="uw-scroll">
                <table class="uw-table">
                    <thead>
                        <tr>
                            <th>Insurer / scheme</th>
                            <th>Product</th>
                            <th>Status</th>
                            <th>Review</th>
                            <th>Last updated</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($entries as $entry)
                            <tr>
                                <td><a class="uw-scheme" href="{{ route('underwriters.matrix.show', $entry) }}">{{ $entry->displayName() }}</a></td>
                                <td>{{ $entry->product_code === 'private_car' ? 'Private Car' : $entry->product_code }}</td>
                                <td><span @class(['status-pill', 'is-active' => $entry->status->value === 'active', 'is-muted' => $entry->status->value !== 'active'])>{{ $entry->status->label() }}</span></td>
                                <td><span @class(['status-pill', 'is-active' => $entry->review_status === 'approved', 'is-review' => $entry->review_status !== 'approved'])>{{ $entry->review_status === 'approved' ? 'Approved' : 'Needs review' }}</span></td>
                                <td>{{ uk_datetime($entry->updated_at) }}@if ($entry->updatedBy) · {{ $entry->updatedBy->name }}@endif</td>
                                <td class="uw-row-actions">
                                    @if ($canManage)
                                        <form method="post" action="{{ route('underwriters.matrix.status', $entry) }}">
                                            @csrf
                                            <input type="hidden" name="status" value="{{ $entry->status->value === 'active' ? 'inactive' : 'active' }}">
                                            <input type="hidden" name="return" value="matrix">
                                            <button class="btn" type="submit">{{ $entry->status->value === 'active' ? 'Deactivate' : 'Activate' }}</button>
                                        </form>
                                    @endif
                                    <a href="{{ route('underwriters.matrix.show', $entry) }}">{{ $canManage ? 'Edit' : 'View' }}</a>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6">No matrix rows are stored for this broker.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $entries->links() }}
        @else
            <section class="file-card">
                <header><h2>Lead source codes</h2></header>
                <p class="hint">This came from the Source Coding sheet. It is not part of insurer appetite.</p>
                <div class="uw-scroll">
                    <table class="uw-table">
                        <thead>
                            <tr><th>Source</th><th>Code</th><th>Review</th><th></th></tr>
                        </thead>
                        <tbody>
                            @forelse ($leadSources as $source)
                                <tr>
                                    <td><strong>{{ $source->source }}</strong></td>
                                    <td>{{ $source->ogi_code }}</td>
                                    <td><span class="status-pill is-review">Needs review</span></td>
                                    <td>
                                        <details>
                                            <summary>Open</summary>
                                            @if ($source->agent_note)<p>{{ $source->agent_note }}</p>@endif
                                            <p>{{ $source->guidance }}</p>
                                        </details>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4">No lead-source guidance has been imported.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
            <section class="file-card">
                <header><h2>Imported workbook notes</h2></header>
                <p class="hint">Imported notes stay here for review. They are not verified underwriting instructions.</p>
                @forelse ($notes as $note)
                    <details class="uw-note">
                        <summary>Workbook note</summary>
                        @if ($note->sensitive && ! $canManage)
                            <p>A sensitive operational note is stored for managers.</p>
                        @else
                            <p>{{ $note->body }}</p>
                        @endif
                    </details>
                @empty
                    <p class="hint">No separate workbook notes are stored.</p>
                @endforelse
            </section>
        @endif
    </div>

    @if ($canManage)
        <div @class(['drawer', 'open' => $errors->any() && old('form') === 'scheme']) id="add-scheme">
            <div class="drawer-backdrop" data-close></div>
            <form class="drawer-card is-wide" method="post" action="{{ route('underwriters.matrix.store') }}">
                @csrf
                <input type="hidden" name="form" value="scheme">
                <header class="drawer-head"><h2>Add scheme</h2><button class="btn" type="button" data-close>Close</button></header>
                <div class="drawer-body">
                    <h3>Basic information</h3>
                    <div class="uw-fields">
                        <div class="field"><label for="name">Scheme name</label><input id="name" name="name" value="{{ old('name') }}" required maxlength="160"></div>
                        <div class="field"><label for="insurer_label">Insurer</label><input id="insurer_label" name="insurer_label" value="{{ old('insurer_label') }}" maxlength="160"></div>
                        <div class="field"><label for="scheme_label">Scheme</label><input id="scheme_label" name="scheme_label" value="{{ old('scheme_label') }}" maxlength="160"></div>
                        <div class="field"><label for="product_code">Product</label>
                            <select id="product_code" name="product_code" required>
                                <option value="private_car">Private Car</option>
                            </select>
                        </div>
                    </div>
                    <h3>Additional information</h3>
                    <div class="uw-fields">
                        <div class="field"><label for="processing">Submission method</label><input id="processing" name="processing" value="{{ old('processing') }}" maxlength="80" placeholder="Manual or EDI"></div>
                        <div class="field is-wide"><label for="setup_instruction">Setup instruction</label><input id="setup_instruction" name="setup_instruction" value="{{ old('setup_instruction') }}" maxlength="80"></div>
                    </div>
                    <p class="hint">A new scheme stays inactive and needs review. Adding it does not approve the appetite or change rating.</p>
                    @if ($errors->any() && old('form') === 'scheme')
                        <div class="banner">{{ $errors->first() }}</div>
                    @endif
                </div>
                <footer class="drawer-foot">
                    <button class="btn" type="button" data-close>Cancel</button>
                    <button class="btn btn-navy" type="submit">Save scheme</button>
                </footer>
            </form>
        </div>
    @endif
@endsection
