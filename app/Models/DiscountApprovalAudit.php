<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'discount_approval_id', 'user_id', 'action', 'original_value', 'proposed_value',
    'funding_source', 'reason', 'rule_version', 'before', 'after',
])]
class DiscountApprovalAudit extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'original_value' => 'decimal:2',
            'proposed_value' => 'decimal:2',
            'before' => 'array',
            'after' => 'array',
        ];
    }

    public function approval(): BelongsTo
    {
        return $this->belongsTo(DiscountApproval::class, 'discount_approval_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
