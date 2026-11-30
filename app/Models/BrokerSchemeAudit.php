<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'provider_scheme_id', 'user_id', 'action', 'summary', 'before', 'after',
])]
class BrokerSchemeAudit extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
        ];
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(ProviderScheme::class, 'provider_scheme_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
