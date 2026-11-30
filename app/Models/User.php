<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Context;

#[Fillable(['name', 'email', 'password', 'phone', 'job_title', 'status', 'requires_approved_location', 'current_brand_id'])]
#[Hidden(['password', 'remember_token', 'mfa_secret', 'mfa_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUlids, Notifiable;

    /**
     * Request-local permission cache, keyed by brand scope.
     *
     * @var array<string, list<string>>
     */
    protected array $resolvedPermissions = [];

    private ?bool $superAdministrator = null;

    private ?Collection $accessibleBrandList = null;

    public function recentUnreadNotifications(int $limit = 8): Collection
    {
        return once(fn (): Collection => $this->unreadNotifications()->latest()->limit($limit)->get());
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'mfa_secret' => 'encrypted',
            'mfa_recovery_codes' => 'encrypted:array',
            'mfa_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'requires_approved_location' => 'boolean',
        ];
    }

    public function brands(): BelongsToMany
    {
        return $this->belongsToMany(Brand::class)
            ->withPivot('is_default')
            ->withTimestamps();
    }

    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class)->withTimestamps();
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class)
            ->withPivot('brand_scope')
            ->withTimestamps();
    }

    public function currentBrand(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'current_brand_id');
    }

    public function isSuperAdmin(): bool
    {
        if ($this->superAdministrator !== null) {
            return $this->superAdministrator;
        }

        if ($this->relationLoaded('roles')) {
            return $this->superAdministrator = $this->roles->contains(
                fn (Role $role): bool => $role->slug === 'super-administrator',
            );
        }

        return $this->superAdministrator = $this->roles()->where('slug', 'super-administrator')->exists();
    }

    public function canAccessBrand(Brand|string $brand): bool
    {
        $brandId = $brand instanceof Brand ? (string) $brand->getKey() : $brand;

        if ($this->isSuperAdmin()) {
            return $brand instanceof Brand || Brand::query()->whereKey($brandId)->exists();
        }

        return $this->brands()->whereKey($brandId)->exists();
    }

    public function accessibleBrands(): Collection
    {
        if ($this->accessibleBrandList instanceof Collection) {
            return $this->accessibleBrandList;
        }

        $this->accessibleBrandList = $this->isSuperAdmin()
            ? Brand::query()->where('status', 'active')->orderBy('name')->get()
            : $this->brands()->where('status', 'active')->orderBy('name')->get();

        return $this->accessibleBrandList;
    }

    public function defaultBrand(): ?Brand
    {
        if (is_string($this->current_brand_id) && $this->current_brand_id !== '') {
            $current = Brand::query()->find($this->current_brand_id);

            if ($current instanceof Brand && $this->canAccessBrand($current)) {
                return $current;
            }
        }

        if ($this->isSuperAdmin()) {
            return Brand::query()->where('code', 'RIV')->where('status', 'active')->first()
                ?? Brand::query()->where('status', 'active')->orderBy('name')->first();
        }

        return $this->brands()
            ->where('status', 'active')
            ->orderByDesc('brand_user.is_default')
            ->orderBy('name')
            ->first();
    }

    public function hasPermission(string $permission, ?string $brandId = null): bool
    {
        $slugs = $this->permissionSlugs($brandId);

        return in_array('*', $slugs, true) || in_array($permission, $slugs, true);
    }

    /**
     * @return list<string>
     */
    public function permissionSlugs(?string $brandId = null): array
    {
        $brandId ??= Context::get('brand_id');
        $cacheKey = is_string($brandId) && $brandId !== '' ? $brandId : '*';

        if (isset($this->resolvedPermissions[$cacheKey])) {
            return $this->resolvedPermissions[$cacheKey];
        }

        if ($this->isSuperAdmin()) {
            return $this->resolvedPermissions[$cacheKey] = ['*'];
        }

        $roles = $this->roles()
            ->with('permissions:id,slug')
            ->where(function ($query) use ($brandId): void {
                $query->where('role_user.brand_scope', '*');

                if (is_string($brandId) && $brandId !== '') {
                    $query->orWhere('role_user.brand_scope', $brandId);
                }
            })
            ->get();

        return $this->resolvedPermissions[$cacheKey] = $roles
            ->flatMap(fn (Role $role) => $role->permissions->pluck('slug'))
            ->unique()
            ->values()
            ->all();
    }

    public function hasMfaEnabled(): bool
    {
        return $this->mfa_confirmed_at !== null;
    }
}
