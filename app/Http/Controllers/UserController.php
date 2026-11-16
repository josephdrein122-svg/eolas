<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(): View
    {
        $this->authorize('viewAny', User::class);
        $brands = auth()->user()->accessibleBrands();
        $roles = Role::query()->with('permissions')->orderBy('name')->get();

        return view('users.index', [
            'users' => User::query()->with(['roles.permissions', 'brands', 'teams'])->orderBy('name')->paginate(PageSize::from(request()))->withQueryString(),
            'roles' => $roles,
            'rolePermissions' => $roles->mapWithKeys(fn (Role $role): array => [$role->id => $role->permissions->pluck('name')->values()->all()]),
            'brands' => $brands,
            'teams' => Team::query()->whereIn('brand_id', $brands->modelKeys())->orderBy('name')->get(),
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
        ]);

        return back()->with('status', 'User updated.');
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
