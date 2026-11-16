<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'quotation_id', 'quote_version_id', 'underwriter_response_id',
    'insurer_name', 'scheme', 'source', 'stage', 'insurer_premium', 'ipt', 'broker_fee',
    'total_customer_premium', 'excess', 'cover', 'inception_date', 'payment_status',
    'issuance_status', 'insurer_policy_reference', 'selected_by', 'selected_at',
])]
class PrivateCarSaleSelection extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'insurer_premium' => 'decimal:2',
            'ipt' => 'decimal:2',
            'broker_fee' => 'decimal:2',
            'total_customer_premium' => 'decimal:2',
            'inception_date' => 'date',
            'selected_at' => 'datetime',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function response(): BelongsTo
    {
        return $this->belongsTo(UnderwriterResponse::class, 'underwriter_response_id');
    }
}
