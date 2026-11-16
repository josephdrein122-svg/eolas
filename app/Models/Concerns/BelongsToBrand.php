<?php

namespace App\Models\Concerns;

use App\Models\Scopes\BrandScope;

trait BelongsToBrand
{
    public static function bootBelongsToBrand(): void
    {
        static::addGlobalScope(new BrandScope);
    }
}
