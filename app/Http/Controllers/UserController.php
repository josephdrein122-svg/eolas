<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Models\ApprovedLoginLocation;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Security\ClientAddress;
use App\Support\AccessCatalogue;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(ClientAddress $addresses): View
    {
        $this->authorize('viewAny', User::class);
        $brands = auth()->user()->accessibleBrands();
        $roles = Role::query()->orderBy('name')->get();
        $assignable = $roles->whereIn('slug', AccessCatalogue::assignableRoleSlugs())->keyBy('slug');
        $roleGroups = collect(AccessCatalogue::roleGroups())
            ->map(fn (array $slugs) => collect($slugs)->map(fn (string $slug) => $assignable->get($slug))->filter()->values())
            ->filter(fn ($group) => $group->isNotEmpty());
        $search = trim(request()->string('q')->toString());
        $roleId = request()->string('role')->toString();

        $users = User::query()
            ->with(['roles.permissions', 'brands', 'teams'])
            ->when($search !== '', function ($query) use ($search): void {
                $term = '%'.str_replace(['%', '_'], '', $search).'%';
                $query->where(function ($query) use ($term): void {
                    $query->where('name', 'like', $term)
                        ->orWhere('email', 'like', $term)
                        ->orWhere('job_title', 'like', $term)
                        ->orWhereHas('roles', fn ($query) => $query->where('name', 'like', $term))
                        ->orWhereHas('brands', fn ($query) => $query->where('name', 'like', $term));
                });
            })
            ->when($roleId !== '', fn ($query) => $query->whereHas('roles', fn ($query) => $query->where('roles.id', $roleId)))
            ->orderBy('name')
            ->paginate(PageSize::from(request()))
            ->withQueryString();

        return view('users.index', [
            'users' => $users,
            'roles' => $roles,
            'roleGroups' => $roleGroups,
            'brands' => $brands,
            'teams' => Team::query()->whereIn('brand_id', $brands->modelKeys())->orderBy('name')->get(),
            'filters' => ['q' => $search, 'role' => $roleId],
            'activeCount' => User::query()->where('status', 'active')->count(),
            'locations' => ApprovedLoginLocation::query()->orderBy('location_name')->get(),
            'currentIp' => $addresses->presented(request()),
            'canManage' => auth()->user()->can('create', User::class),
        ]);
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        $brands = collect($request->validated('brand_ids'))
            ->filter(fn (string $brandId): bool => $request->user()->canAccessBrand($brandId))
            ->values();

        abort_if($brands->isEmpty(), 403);

        DB::transaction(function () use ($request, $brands): void {
            $user = User::query()->create([
                'name' => $request->validated('name'),
                'email' => $request->validated('email'),
                'password' => $request->validated('password'),
                'job_title' => $request->validated('job_title'),
                'status' => 'active',
                'requires_approved_location' => $this->requiresApprovedLocation($request),
                'current_brand_id' => $brands->first(),
            ]);

            $user->brands()->sync($brands->mapWithKeys(fn (string $id, int $index): array => [$id => ['is_default' => $index === 0]])->all());

            foreach ($brands as $brandId) {
                $user->roles()->attach($request->validated('role_id'), ['brand_scope' => $brandId]);
            }
        });

        return back()->with('status', 'User created.');
    }

    public function update(UpdateUserRequest $request, User $user, ActivityRecorder $activity): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin() || ! $user->isSuperAdmin(), 403);

        if ($user->is($request->user()) && $request->validated('status') !== 'active') {
            session()->flash('user_modal', $user->id);

            throw ValidationException::withMessages([
                'status' => 'You cannot deactivate your own account.',
            ]);
        }

        $managedBrandIds = $request->user()->accessibleBrands()->modelKeys();
        $brands = collect($request->validated('brand_ids'))
            ->filter(fn (string $brandId): bool => $request->user()->canAccessBrand($brandId))
            ->values();

        abort_if($brands->isEmpty(), 403);

        $teams = Team::query()
            ->whereIn('brand_id', $managedBrandIds)
            ->whereIn('id', $request->validated('team_ids') ?? [])
            ->pluck('id');
        $keptTeams = $user->teams()->whereNotIn('teams.brand_id', $managedBrandIds)->pluck('teams.id');
        $keptBrands = $user->brands()->whereNotIn('brands.id', $managedBrandIds)->pluck('brands.id');
        $allBrands = $keptBrands->merge($brands)->unique()->values();
        $currentDefault = $user->brands()->wherePivot('is_default', true)->pluck('brands.id')->first();
        $defaultBrand = $allBrands->contains($currentDefault) ? $currentDefault : $allBrands->first();

        DB::transaction(function () use ($request, $user, $brands, $teams, $keptTeams, $managedBrandIds, $allBrands, $defaultBrand): void {
            $user->fill([
                'name' => $request->validated('name'),
                'email' => $request->validated('email'),
                'job_title' => $request->validated('job_title'),
                'status' => $request->validated('status'),
                'requires_approved_location' => $this->requiresApprovedLocation($request),
            ])->save();

            $user->brands()->sync($allBrands->mapWithKeys(fn (string $id): array => [$id => ['is_default' => $id === $defaultBrand]])->all());
            $user->roles()->newPivotStatement()
                ->where('user_id', $user->id)
                ->whereIn('brand_scope', $managedBrandIds)
                ->delete();

            foreach ($brands as $brandId) {
                $user->roles()->attach($request->validated('role_id'), ['brand_scope' => $brandId]);
            }

            $user->teams()->sync($keptTeams->merge($teams)->unique()->values()->all());
            $user->unsetRelation('brands');

            if (! $user->canAccessBrand((string) $user->current_brand_id)) {
                $user->fill(['current_brand_id' => $brands->first()])->save();
            }
        });

        $activity->record($user, 'user.updated', 'An administrator updated this user account.', null, [
            'status' => $request->validated('status'),
            'role_id' => $request->validated('role_id'),
            'brand_ids' => $brands->all(),
            'requires_approved_location' => $this->requiresApprovedLocation($request),
        ]);

        return back()->with('status', 'User updated.');
    }

    private function requiresApprovedLocation(StoreUserRequest|UpdateUserRequest $request): bool
    {
        $role = Role::query()->find($request->validated('role_id'));

        if ($role?->slug === 'super-administrator') {
            return false;
        }

        return ! $request->boolean('allow_remote_login');
    }

    public function resetPassword(User $user, ActivityRecorder $activity): RedirectResponse
    {
        $this->authorize('update', $user);
        abort_unless(auth()->user()->isSuperAdmin() || ! $user->isSuperAdmin(), 403);

        $status = Password::sendResetLink(['email' => $user->email]);
        $activity->record($user, 'user.password_reset_requested', 'An administrator requested a password reset link.');

        if ($status !== Password::RESET_LINK_SENT) {
            throw ValidationException::withMessages([
                'password' => 'A password reset link could not be sent.',
            ]);
        }

        return back()->with('status', 'A password reset link was sent.');
    }
}
