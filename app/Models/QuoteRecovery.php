<?php

namespace App\Models;

use App\Enums\RecoveryStatus;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'quotation_id', 'lost_reason_id', 'assigned_user_id', 'source', 'status',
    'estimated_revenue', 'estimate_basis', 'next_action', 'last_contact_at',
    'requote_required', 'requote_reason', 'contact_note',
])]
class QuoteRecovery extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => RecoveryStatus::class,
            'estimated_revenue' => 'decimal:2',
            'last_contact_at' => 'datetime',
            'requote_required' => 'boolean',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function lostReason(): BelongsTo
    {
        return $this->belongsTo(QuotationLostReason::class, 'lost_reason_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }
}
