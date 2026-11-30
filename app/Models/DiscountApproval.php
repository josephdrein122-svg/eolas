<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'quotation_id', 'insurer_quote_option_id', 'requested_by', 'assigned_to', 'decided_by',
    'adjustment', 'calculation_basis', 'existing_price', 'proposed_price', 'adjustment_amount', 'insurer_total',
    'funding_source', 'funding_breakdown', 'authority_limit', 'reason', 'status', 'decision_notes', 'decided_at', 'expires_at',
    'rule_version', 'within_authority', 'task_id',
])]
class DiscountApproval extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'existing_price' => 'decimal:2',
            'proposed_price' => 'decimal:2',
            'adjustment_amount' => 'decimal:2',
            'insurer_total' => 'decimal:2',
            'authority_limit' => 'decimal:2',
            'funding_breakdown' => 'array',
            'decided_at' => 'datetime',
            'expires_at' => 'datetime',
            'within_authority' => 'boolean',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function option(): BelongsTo
    {
        return $this->belongsTo(InsurerQuoteOption::class, 'insurer_quote_option_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function audits(): HasMany
    {
        return $this->hasMany(DiscountApprovalAudit::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'pending';
    }
}
