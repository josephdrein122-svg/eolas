@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div><h1>Users & teams</h1></div>
        @can('create', App\Models\User::class)
            <button class="btn btn-primary" type="button" data-open-create>Create user</button>
        @endcan
    </header>
    <section class="card"><div class="table-wrap"><table>
        <thead><tr><th>Name</th><th>Email</th><th>Roles</th><th>Brands</th><th></th></tr></thead>
        <tbody>
            @foreach ($users as $user)
                @php
                    $editor = [
                        'name' => $user->name,
                        'email' => $user->email,
                        'job_title' => $user->job_title,
                        'status' => $user->status,
                        'role_id' => $user->roles->first()?->id,
                        'brand_ids' => $user->brands->pluck('id')->all(),
                        'team_ids' => $user->teams->pluck('id')->all(),
                        'update_url' => route('users.update', $user),
                        'reset_url' => route('users.password-reset', $user),
                    ];
                @endphp
                <tr>
                    <td>{{ $user->name }}</td>
                    <td>{{ $user->email }}</td>
                    <td>{{ $user->roles->pluck('name')->unique()->join(', ') }}</td>
                    <td>{{ $user->brands->pluck('name')->join(', ') }}</td>
                    <td>
                        @can('update', $user)
                            <button class="btn" type="button" data-open-user="user-editor-{{ $user->id }}">Manage</button>
                            <script type="application/json" id="user-editor-{{ $user->id }}">@json($editor)</script>
                        @endcan
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table></div>{{ $users->links() }}</section>

    @can('create', App\Models\User::class)
        <script type="application/json" data-role-permissions>@json($rolePermissions)</script>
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
                    <div class="field"><label for="user-name">Name</label><input id="user-name" name="name" value="{{ old('name') }}" required></div>
                    <div class="field"><label for="user-email">Email</label><input id="user-email" name="email" type="email" value="{{ old('email') }}" required></div>
                    <div class="field"><label for="user-job">Job title</label><input id="user-job" name="job_title" value="{{ old('job_title') }}"></div>
                    <div class="field"><label for="user-status">Account status</label>
                        <select id="user-status" name="status">
                            <option value="active" @selected(old('status', 'active') === 'active')>Active</option>
                            <option value="inactive" @selected(old('status') === 'inactive')>Inactive</option>
                        </select>
                    </div>
                    <div class="field"><label for="user-role">Role</label>
                        <select id="user-role" name="role_id" data-user-role>
                            @foreach ($roles as $role)
                                <option value="{{ $role->id }}" @selected(old('role_id') === $role->id)>{{ $role->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <p class="user-permissions" data-user-permissions>The selected role determines this person's permissions.</p>
                    <fieldset class="field">
                        <legend>Brand access</legend>
                        @foreach ($brands as $brand)
                            <label><input type="checkbox" name="brand_ids[]" value="{{ $brand->id }}" @checked(in_array($brand->id, old('brand_ids', []), true))> {{ $brand->name }}</label>
                        @endforeach
                    </fieldset>
                    <fieldset class="field">
                        <legend>Team membership</legend>
                        @forelse ($teams as $team)
                            <label><input type="checkbox" name="team_ids[]" value="{{ $team->id }}" @checked(in_array($team->id, old('team_ids', []), true))> {{ $team->name }}</label>
                        @empty
                            <p class="hint">No teams are available for the brands you can access.</p>
                        @endforelse
                    </fieldset>
                </div>
                <div class="user-modal-foot">
                    <button class="btn" type="button" data-close-user>Cancel</button>
                    <button class="btn btn-primary" type="submit">Save</button>
                </div>
            </form>
            <form class="user-reset" method="post" action="{{ session('user_modal') ? route('users.password-reset', session('user_modal')) : '' }}" data-user-reset @if (session('user_modal')) data-ready="1" @endif>
                @csrf
                <p>Password changes are sent through the existing reset link. This form does not set a password.</p>
                <button class="btn" type="submit">Email a password reset link</button>
            </form>
        </dialog>
    @endcan

    @can('create', App\Models\User::class)
        <dialog class="user-modal" data-create-user @if ($errors->any() && ! session('user_modal')) data-open="1" @endif>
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
                    <div class="field"><label>Name</label><input name="name" value="{{ old('name') }}" required></div>
                    <div class="field"><label>Email</label><input name="email" type="email" value="{{ old('email') }}" required></div>
                    <div class="field"><label>Password</label><input name="password" type="password" required></div>
                    <div class="field"><label>Job title</label><input name="job_title" value="{{ old('job_title') }}"></div>
                    <div class="field"><label>Role</label><select name="role_id">@foreach ($roles as $role)<option value="{{ $role->id }}">{{ $role->name }}</option>@endforeach</select></div>
                    <div class="field"><label>Brands</label><select name="brand_ids[]" multiple required>@foreach ($brands as $brand)<option value="{{ $brand->id }}">{{ $brand->name }}</option>@endforeach</select></div>
                </div>
                <div class="user-modal-foot">
                    <button class="btn" type="button" data-close-create>Cancel</button>
                    <button class="btn btn-primary" type="submit">Create user</button>
                </div>
            </form>
        </dialog>
    @endcan
@endsection
