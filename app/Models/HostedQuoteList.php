<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'environment', 'ogi_product', 'country', 'requestor_fingerprint',
    'list_name', 'field_path', 'checksum', 'fetch_status', 'source',
    'refreshed_at', 'last_success_at', 'metadata',
])]
class HostedQuoteList extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'refreshed_at' => 'datetime',
            'last_success_at' => 'datetime',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function values(): HasMany
    {
        return $this->hasMany(HostedQuoteValue::class);
    }

    public function stale(): bool
    {
        return $this->last_success_at === null || $this->last_success_at->lt(now()->subDay());
    }
}
