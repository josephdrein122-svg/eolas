<?php

namespace App\Policies;

use App\Models\Claim;
use App\Models\User;

class ClaimPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('claims.view');
    }

    public function view(User $user, Claim $claim): bool
    {
        return $user->hasPermission('claims.view') && $user->canAccessBrand($claim->brand_id);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('claims.manage');
    }
}
