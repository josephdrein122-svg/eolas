<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'ogi_product', 'eolas_product_code', 'environment', 'country',
    'requestor_configured', 'broker_reference_configured', 'enabled', 'rating_authorised',
    'last_successful_test_at', 'last_error',
])]
class HostedQuoteConfiguration extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'requestor_configured' => 'boolean',
            'broker_reference_configured' => 'boolean',
            'enabled' => 'boolean',
            'rating_authorised' => 'boolean',
            'last_successful_test_at' => 'datetime',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }
}
