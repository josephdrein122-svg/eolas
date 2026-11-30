<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'quotation_id', 'insurer_quote_option_id', 'pricing_rule_id', 'requested_by', 'assigned_to',
    'decided_by', 'kind', 'provider', 'insurer_name', 'scheme_code', 'reason', 'evidence', 'status',
    'decision_notes', 'decided_at', 'rule_version', 'insurer_outcome', 'task_id',
])]
class BrokerReferral extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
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

    public function rule(): BelongsTo
    {
        return $this->belongsTo(PricingRule::class, 'pricing_rule_id');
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

    public function events(): HasMany
    {
        return $this->hasMany(BrokerReferralEvent::class);
    }

    public function isBlocking(): bool
    {
        return in_array($this->status, ['open', 'more_information', 'referred_to_insurer', 'awaiting_insurer'], true)
            && $this->kind !== 'scheme_exclusion';
    }
}
