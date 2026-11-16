<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'environment', 'ogi_product', 'country', 'requestor_fingerprint',
    'scheme_reference', 'vt', 'description', 'status', 'last_verified_at', 'metadata',
])]
class HostedQuoteScheme extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'last_verified_at' => 'datetime',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }
}
