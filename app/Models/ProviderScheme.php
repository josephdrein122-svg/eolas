<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'brand_id', 'provider', 'product_code', 'insurer_name', 'scheme_code', 'scheme_name',
    'provider_key', 'discovery_status', 'source_label', 'exhaustive', 'seen_count',
    'first_seen_at', 'last_seen_at', 'metadata',
])]
class ProviderScheme extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'exhaustive' => 'boolean',
            'metadata' => 'array',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function control(): HasOne
    {
        return $this->hasOne(BrokerSchemeControl::class);
    }

    public function audits(): HasMany
    {
        return $this->hasMany(BrokerSchemeAudit::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ProviderSchemeDocument::class);
    }

    public function label(): string
    {
        $insurer = filled($this->insurer_name) ? $this->insurer_name : 'Insurer not named';
        $scheme = filled($this->scheme_code) ? $this->scheme_code : ($this->scheme_name ?: 'No scheme identifier');

        return $insurer.' · '.$scheme;
    }
}
