<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class BrandProductPivot extends Pivot
{
    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'settings' => 'array',
        ];
    }
}
