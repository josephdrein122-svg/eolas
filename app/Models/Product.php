<?php

namespace App\Models;

use App\Enums\RecordStatus;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'name', 'category', 'description', 'status'])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => RecordStatus::class,
        ];
    }

    public function versions(): HasMany
    {
        return $this->hasMany(ProductVersion::class)->orderByDesc('version');
    }

    public function schemes(): HasMany
    {
        return $this->hasMany(Scheme::class);
    }

    public function brands(): BelongsToMany
    {
        return $this->belongsToMany(Brand::class)
            ->using(BrandProductPivot::class)
            ->withPivot(['is_active', 'settings']);
    }

    public function currentVersion(): ?ProductVersion
    {
        return $this->versions()->where('status', 'active')->orderByDesc('version')->first();
    }
}
