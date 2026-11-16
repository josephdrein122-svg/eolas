<?php

namespace App\Policies;

use App\Models\Quotation;
use App\Models\User;

class QuotationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('quotes.view');
    }

    public function view(User $user, Quotation $quotation): bool
    {
        return $user->hasPermission('quotes.view') && $user->canAccessBrand($quotation->brand_id);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('quotes.create');
    }
}
