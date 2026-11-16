<?php

namespace App\Models;

use Database\Factories\BrandSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'key', 'value'])]
class BrandSetting extends Model
{
    /** @use HasFactory<BrandSettingFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'value' => 'array',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }
}
