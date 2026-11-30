<?php

namespace App\Services\Sales;

use App\Models\SalesAuthority;
use App\Models\User;
use Illuminate\Support\Collection;

class SalesAuthorityResolver
{
    public function for(User $user, string $brandId): SalesAuthorityProfile
    {
        $records = SalesAuthority::query()->where('brand_id', $brandId)->get();
        $userRecord = $records->first(fn (SalesAuthority $record): bool => $record->scope === 'user' && $record->user_id === $user->id);

        if ($userRecord instanceof SalesAuthority) {
            return $this->profile($userRecord);
        }

        $roleIds = $user->roles()
            ->where(function ($query) use ($brandId): void {
                $query->where('role_user.brand_scope', '*')->orWhere('role_user.brand_scope', $brandId);
            })
            ->pluck('roles.id');
        $roleRecords = $records->filter(fn (SalesAuthority $record): bool => $record->scope === 'role' && $roleIds->contains($record->role_id))->values();

        if ($roleRecords->isNotEmpty()) {
            return $this->profile($this->narrowest($roleRecords));
        }

        $teamIds = $user->teams()->where('teams.brand_id', $brandId)->pluck('teams.id');
        $teamRecords = $records->filter(fn (SalesAuthority $record): bool => $record->scope === 'team' && $teamIds->contains($record->team_id))->values();

        if ($teamRecords->isNotEmpty()) {
            return $this->profile($this->narrowest($teamRecords));
        }

        $brandRecord = $records->first(fn (SalesAuthority $record): bool => $record->scope === 'brand');

        return $brandRecord instanceof SalesAuthority ? $this->profile($brandRecord) : SalesAuthorityProfile::unrestricted();
    }

    public function isDirector(User $user, string $brandId): bool
    {
        return $this->hasRole($user, $brandId, ['super-administrator', 'group-administrator']);
    }

    public function isFinance(User $user, string $brandId): bool
    {
        return $this->hasRole($user, $brandId, ['finance']);
    }

    public function director(User $requester, string $brandId): ?User
    {
        return User::query()
            ->where('status', 'active')
            ->when($requester->id !== null, fn ($query) => $query->whereKeyNot($requester->id))
            ->whereHas('brands', fn ($query) => $query->where('brands.id', $brandId))
            ->whereHas('roles', function ($query) use ($brandId): void {
                $query->whereIn('slug', ['super-administrator', 'group-administrator'])
                    ->where(function ($query) use ($brandId): void {
                        $query->where('role_user.brand_scope', '*')->orWhere('role_user.brand_scope', $brandId);
                    });
            })
            ->orderBy('name')
            ->first();
    }

    public function canApprove(User $user, string $brandId): bool
    {
        $personal = SalesAuthority::query()
            ->where('brand_id', $brandId)
            ->where('scope', 'user')
            ->where('user_id', $user->id)
            ->first();

        if ($personal instanceof SalesAuthority) {
            return $personal->approve_referrals || $user->hasPermission('products.configure', $brandId);
        }

        return $user->hasPermission('products.configure', $brandId)
            || $user->hasPermission('commercial_rules.approve', $brandId)
            || $this->for($user, $brandId)->approveReferrals;
    }

    public function canActivateRules(User $user, string $brandId): bool
    {
        if (! $user->hasPermission('products.configure', $brandId)) {
            return false;
        }

        $personal = SalesAuthority::query()
            ->where('brand_id', $brandId)
            ->where('scope', 'user')
            ->where('user_id', $user->id)
            ->first();

        if ($personal instanceof SalesAuthority) {
            return $personal->activate_pricing_rules;
        }

        $profile = $this->for($user, $brandId);

        return ! $profile->configured || $profile->activatePricingRules;
    }

    public function anyManager(string $brandId): ?User
    {
        return $this->manager(new User, $brandId);
    }

    public function manager(User $requester, string $brandId): ?User
    {
        foreach (['sales-manager', 'product-manager', 'branch-manager'] as $slug) {
            $manager = User::query()
                ->where('status', 'active')
                ->when($requester->id !== null, fn ($query) => $query->whereKeyNot($requester->id))
                ->whereHas('brands', fn ($query) => $query->where('brands.id', $brandId))
                ->whereHas('roles', function ($query) use ($slug, $brandId): void {
                    $query->where('slug', $slug)->where(function ($query) use ($brandId): void {
                        $query->where('role_user.brand_scope', '*')->orWhere('role_user.brand_scope', $brandId);
                    });
                })
                ->orderBy('name')
                ->first();

            if ($manager instanceof User) {
                return $manager;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $slugs
     */
    private function hasRole(User $user, string $brandId, array $slugs): bool
    {
        return $user->roles()
            ->whereIn('slug', $slugs)
            ->where(function ($query) use ($brandId): void {
                $query->where('role_user.brand_scope', '*')->orWhere('role_user.brand_scope', $brandId);
            })
            ->exists();
    }

    public function canViewCommission(User $user, string $brandId): bool
    {
        $profile = $this->for($user, $brandId);

        if ($profile->configured) {
            return $profile->viewCommission;
        }

        return true;
    }

    /**
     * @param  Collection<int, SalesAuthority>  $records
     */
    private function narrowest(Collection $records): SalesAuthority
    {
        return $records->sortBy(fn (SalesAuthority $record): float => (float) $record->max_fixed_discount)->first();
    }

    private function profile(SalesAuthority $record): SalesAuthorityProfile
    {
        $products = is_array($record->product_codes) ? array_values(array_filter($record->product_codes, 'is_string')) : [];

        return new SalesAuthorityProfile(
            source: $record,
            productCodes: $products,
            manualQuotes: $record->manual_quotes,
            amendBrokerFees: $record->amend_broker_fees,
            maxFixedDiscount: (string) $record->max_fixed_discount,
            maxPercentDiscount: (string) $record->max_percent_discount,
            maxFeeWaiver: (string) $record->max_fee_waiver,
            maxPriceIncrease: (string) $record->max_price_increase,
            requestOverrides: $record->request_overrides,
            approveReferrals: $record->approve_referrals,
            activatePricingRules: $record->activate_pricing_rules,
            viewCommission: $record->view_commission,
            authoriseQuotes: $record->authorise_quotes,
            configured: true,
        );
    }
}
