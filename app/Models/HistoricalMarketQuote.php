<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'thread_id', 'evidence_key', 'quotation_id', 'product_code', 'risk', 'placement_outcome',
])]
class HistoricalMarketQuote extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'risk' => 'array',
        ];
    }

    public function responses(): HasMany
    {
        return $this->hasMany(HistoricalMarketResponse::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }
}
