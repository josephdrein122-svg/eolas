@extends('layouts.app')
@section('content')
    @php
        $query = request()->except('page');
    @endphp
    <div class="access-desk">
        <header class="page-header">
            <div>
                <h1>Users &amp; teams</h1>
                <p>People who can sign in to this brokerage.</p>
            </div>
            @if ($canManage)
                <button class="btn product-configure" type="button" data-open-create>
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Create user
                </button>
            @endif
        </header>

        <section class="card" aria-label="Users list">
            <form class="access-filters" method="get" action="{{ route('users.index') }}">
                <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="Search name, email, role, or brand..." aria-label="Search name, email, role, or brand">
                <select name="role" aria-label="Role">
                    <option value="">All roles</option>
                    @include('users.partials.role-options')
                </select>
                <button class="btn" type="submit">Filter</button>
                <span class="product-chip"><span class="work-dot is-green"></span>{{ $activeCount }} active {{ $activeCount === 1 ? 'account' : 'accounts' }}</span>
            </form>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Roles</th>
                            <th>Brands</th>
                            <th>Manage</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($users as $user)
                            @php
                                $editor = [
                                    'name' => $user->name,
                                    'email' => $user->email,
                                    'job_title' => $user->job_title,
                                    'status' => $user->status,
                                    'role_id' => $user->roles->first()?->id,
                                    'role_name' => $user->roles->first()?->name,
                                    'role_description' => $user->roles->first()?->description,
                                    'brand_ids' => $user->brands->pluck('id')->all(),
                                    'team_ids' => $user->teams->pluck('id')->all(),
                                    'requires_approved_location' => (bool) $user->requires_approved_location,
                                    'update_url' => route('users.update', $user),
                                    'reset_url' => route('users.password-reset', $user),
                                ];
                            @endphp
                            <tr>
                                <td><strong>{{ $user->name }}</strong></td>
                                <td class="is-muted">{{ $user->email }}</td>
                                <td>
                                    @forelse ($user->roles->unique('id') as $role)
                                        <span class="product-chip"><span class="work-dot is-green"></span>{{ $role->name }}</span>
                                    @empty
                                        <span class="is-muted">No role</span>
                                    @endforelse
                                </td>
                                <td>
                                    <div class="access-pills">
                                        @foreach ($user->brands as $brand)
                                            <span class="product-chip"><span class="work-dot is-slate"></span>{{ $brand->name }}</span>
                                        @endforeach
                                    </div>
                                </td>
                                <td>
                                    @can('update', $user)
                                        <button class="btn access-manage" type="button" data-open-user="user-editor-{{ $user->id }}">Manage</button>
                                        <script type="application/json" id="user-editor-{{ $user->id }}">@json($editor)</script>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5">No users match this filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="access-pager">
                <div>{{ $users->total() }} {{ $users->total() === 1 ? 'record' : 'records' }} · page {{ $users->currentPage() }} of {{ max(1, $users->lastPage()) }}</div>
                <div class="access-pager-btns">
                    <span>Rows</span>
                    <form method="get" action="{{ route('users.index') }}">
                        @foreach (request()->except(['page', 'per_page']) as $key => $value)
                            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                        @endforeach
                        <select name="per_page" aria-label="Rows per page" onchange="this.form.submit()">
                            @foreach (App\Support\PageSize::options() as $size)
                                <option value="{{ $size }}" @selected($users->perPage() === $size)>{{ $size }}</option>
                            @endforeach
                        </select>
                    </form>
                    @if ($users->onFirstPage())
                        <span class="is-disabled">Previous</span>
                    @else
                        <a href="{{ $users->previousPageUrl() }}">Previous</a>
                    @endif
                    @foreach ($users->getUrlRange(max(1, $users->currentPage() - 2), min($users->lastPage(), $users->currentPage() + 2)) as $page => $url)
                        <a @class(['is-current' => $page === $users->currentPage()]) href="{{ $url }}">{{ $page }}</a>
                    @endforeach
                    @if ($users->hasMorePages())
                        <a href="{{ $users->nextPageUrl() }}">Next</a>
                    @else
                        <span class="is-disabled">Next</span>
                    @endif
                </div>
            </div>
        </section>

        @if ($canManage)
            <section class="card" aria-label="Approved login locations">
                <div class="access-card-head">
                    <div>
                        <h2>Approved login locations</h2>
                        <p>Sign-in is limited to these public IP addresses. Tick “Allow sign-in from anywhere” on a person to make an exception. If a site’s internet provider changes its public IP, update it here or those people cannot sign in.</p>
                    </div>
                    <button class="btn product-configure" type="button" data-open-location>Add location</button>
                </div>
                <div class="access-ip" data-public-ip>
                    <span>Your current public IP</span>
                    <strong data-public-ip-value>{{ $currentIp !== '' ? $currentIp : 'Not available from this connection' }}</strong>
                    @if ($currentIp !== '')
                        <button class="btn" type="button" data-use-current-ip data-ip="{{ $currentIp }}">Add current IP as approved location</button>
                    @endif
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Location</th>
                                <th>Public IP</th>
                                <th>Status</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($locations as $location)
                                <tr>
                                    <td><strong>{{ $location->location_name }}</strong></td>
                                    <td>{{ $location->public_ip }}</td>
                                    <td><span class="product-chip"><span class="work-dot {{ $location->isActive() ? 'is-green' : 'is-slate' }}"></span>{{ $location->isActive() ? 'Active' : 'Inactive' }}</span></td>
                                    <td>
                                        <button class="btn access-manage" type="button" data-edit-location="{{ $location->id }}" data-name="{{ $location->location_name }}" data-ip="{{ $location->public_ip }}" data-status="{{ $location->status }}" data-url="{{ route('users.locations.update', $location) }}">Edit</button>
                                        <form method="post" action="{{ route('users.locations.destroy', $location) }}" onsubmit="return confirm('Remove this approved location?')">
                                            @csrf
                                            @method('DELETE')
                                            <button class="access-remove" type="submit">Remove</button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4">No approved locations yet. Add the public IP of each office. Until one is active, only people allowed to sign in from anywhere can get in.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>

    @if ($canManage)
        <form id="user-reset" method="post" data-user-reset hidden>@csrf</form>
        <dialog class="user-modal" data-user-modal @if (session('user_modal')) data-open="1" @endif>
            <form method="post" action="{{ session('user_modal') ? route('users.update', session('user_modal')) : '' }}" data-user-form @if (session('user_modal')) data-ready="1" @endif>
                @csrf
                @method('PUT')
                <div class="user-modal-head">
                    <div>
                        <h2>Manage user</h2>
                        <p>Account, role, brand access and team membership. Password changes use a reset link.</p>
                    </div>
                    <button class="btn" type="button" data-close-user>Cancel</button>
                </div>
                <div class="user-modal-body">
                    <div class="access-grid">
                        <div class="field"><label for="user-name">Name</label><input id="user-name" name="name" value="{{ old('name') }}" required></div>
                        <div class="field"><label for="user-email">Email</label><input id="user-email" name="email" type="email" value="{{ old('email') }}" required></div>
                        <div class="field"><label for="user-job">Job title</label><input id="user-job" name="job_title" value="{{ old('job_title') }}"></div>
                        <div class="field"><label for="user-status">Account status</label>
                            <select id="user-status" name="status">
                                <option value="active" @selected(old('status', 'active') === 'active')>Active</option>
                                <option value="inactive" @selected(old('status') === 'inactive')>Inactive</option>
                            </select>
                        </div>
                    </div>
                    <div class="field"><label for="user-role">Role</label>
                        <select id="user-role" name="role_id" data-user-role>
                            @include('users.partials.role-options')
                        </select>
                        <p class="hint" data-role-summary>Choose the work this person does.</p>
                    </div>
                    @include('users.partials.brand-access')
                    <fieldset class="field">
                        <legend>Team membership</legend>
                        <div class="access-checks">
                            @forelse ($teams as $team)
                                <label><input type="checkbox" name="team_ids[]" value="{{ $team->id }}" @checked(in_array($team->id, old('team_ids', []), true))> {{ $team->name }}</label>
                            @empty
                                <p class="hint">No teams are available for the brands you can access.</p>
                            @endforelse
                        </div>
                    </fieldset>
                    <label class="access-lock">
                        <input type="checkbox" name="allow_remote_login" value="1" data-user-location @checked(old('allow_remote_login'))>
                        <span><strong>Allow sign-in from anywhere</strong><br>Leave this off so the person can sign in only from an active approved IP. Tick it to let them sign in from any network. Super administrators are ticked.</span>
                    </label>
                    <div class="access-reset">
                        <span>Password changes are sent through the existing reset link. This form does not set a password.</span>
                        <button class="btn product-configure" type="submit" form="user-reset">Email a password reset link</button>
                    </div>
                </div>
                <div class="user-modal-foot">
                    <button class="btn" type="button" data-close-user>Cancel</button>
                    <button class="btn product-configure" type="submit">Save</button>
                </div>
            </form>
        </dialog>

        <dialog class="user-modal" data-create-user @if ($errors->any() && ! session('user_modal') && ! old('location_name')) data-open="1" @endif>
            <form method="post" action="{{ route('users.store') }}">
                @csrf
                <div class="user-modal-head">
                    <div>
                        <h2>Create user</h2>
                        <p>The password is set by an authorised administrator when the account is created.</p>
                    </div>
                    <button class="btn" type="button" data-close-create>Cancel</button>
                </div>
                <div class="user-modal-body">
                    <div class="access-grid">
                        <div class="field"><label>Name</label><input name="name" value="{{ old('name') }}" required></div>
                        <div class="field"><label>Email</label><input name="email" type="email" value="{{ old('email') }}" required></div>
                        <div class="field"><label>Password</label><input name="password" type="password" required></div>
                        <div class="field"><label>Job title</label><input name="job_title" value="{{ old('job_title') }}"></div>
                    </div>
                    <div class="field"><label>Role</label>
                        <select name="role_id" data-create-roles>
                            @include('users.partials.role-options')
                        </select>
                        <p class="hint" data-role-summary>Choose the work this person does.</p>
                    </div>
                    @include('users.partials.brand-access')
                    <label class="access-lock">
                        <input type="checkbox" name="allow_remote_login" value="1" @checked(old('allow_remote_login'))>
                        <span><strong>Allow sign-in from anywhere</strong><br>Leave this off. A new account can sign in only from an approved office IP.</span>
                    </label>
                </div>
                <div class="user-modal-foot">
                    <button class="btn" type="button" data-close-create>Cancel</button>
                    <button class="btn product-configure" type="submit">Create user</button>
                </div>
            </form>
        </dialog>

        <dialog class="user-modal" data-location-modal @if (session('location_modal') || ($errors->any() && old('location_name'))) data-open="1" @endif>
            <form method="post" action="{{ route('users.locations.store') }}" data-location-form data-store="{{ route('users.locations.store') }}">
                @csrf
                <div class="user-modal-head">
                    <div>
                        <h2 data-location-title>Add approved location</h2>
                        <p>Use the public IP address of the office, not a private network address.</p>
                    </div>
                    <button class="btn" type="button" data-close-location>Cancel</button>
                </div>
                <div class="user-modal-body">
                    <div class="field"><label for="location-name">Location name</label><input id="location-name" name="location_name" value="{{ old('location_name') }}" required placeholder="Main office"></div>
                    <div class="field"><label for="location-ip">Public IP</label><input id="location-ip" name="public_ip" value="{{ old('public_ip') }}" required placeholder="82.10.20.30"></div>
                    <div class="field"><label for="location-status">Status</label>
                        <select id="location-status" name="status">
                            <option value="active" @selected(old('status', 'active') === 'active')>Active</option>
                            <option value="inactive" @selected(old('status') === 'inactive')>Inactive</option>
                        </select>
                    </div>
                </div>
                <div class="user-modal-foot">
                    <button class="btn" type="button" data-close-location>Cancel</button>
                    <button class="btn product-configure" type="submit">Save location</button>
                </div>
            </form>
        </dialog>
    @endif
@endsection
