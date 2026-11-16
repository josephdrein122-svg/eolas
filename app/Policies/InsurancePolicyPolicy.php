<?php

namespace App\Policies;

use App\Models\InsurancePolicy;
use App\Models\User;

class InsurancePolicyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('policies.view');
    }

    public function view(User $user, InsurancePolicy $insurancePolicy): bool
    {
        return $user->hasPermission('policies.view') && $user->canAccessBrand($insurancePolicy->brand_id);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('policies.create');
    }
}
