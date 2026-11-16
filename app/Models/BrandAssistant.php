<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'key', 'name', 'description', 'instructions', 'roles', 'sources',
    'enabled', 'status', 'version', 'history', 'updated_by',
])]
class BrandAssistant extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'roles' => 'array',
            'sources' => 'array',
            'history' => 'array',
            'enabled' => 'boolean',
        ];
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
