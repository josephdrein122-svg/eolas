<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'product_id', 'insurer_id', 'scheme_id', 'new_business_enabled',
    'servicing_retained', 'reason', 'effective_from', 'created_by',
])]
class InsurerAvailability extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'new_business_enabled' => 'boolean',
            'servicing_retained' => 'boolean',
            'effective_from' => 'date',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class);
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(Scheme::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
