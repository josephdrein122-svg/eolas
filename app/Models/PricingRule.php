<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'provider_scheme_id', 'product_code', 'name', 'rule_type', 'status', 'priority',
    'effective_from', 'effective_until', 'condition_field', 'condition_operator', 'condition_value',
    'condition_value_to', 'extra_conditions', 'action', 'calculation_basis', 'adjustment_value', 'funding_source',
    'permitted_limit', 'rationale', 'audience', 'approved_by', 'approved_at', 'created_by', 'updated_by',
])]
class PricingRule extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'adjustment_value' => 'decimal:2',
            'permitted_limit' => 'decimal:2',
            'effective_from' => 'date',
            'effective_until' => 'date',
            'extra_conditions' => 'array',
            'approved_at' => 'datetime',
        ];
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(ProviderScheme::class, 'provider_scheme_id');
    }

    public function audits(): HasMany
    {
        return $this->hasMany(PricingRuleAudit::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isCurrentOn(string $date): bool
    {
        $starts = $this->effective_from === null || $this->effective_from->toDateString() <= $date;
        $ends = $this->effective_until === null || $this->effective_until->toDateString() >= $date;

        return $starts && $ends;
    }

    public function isAuthorised(): bool
    {
        return $this->status === 'active' && $this->approved_at !== null;
    }

    public function typeLabel(): string
    {
        return match ($this->rule_type) {
            'postcode_discount' => 'Postcode discount',
            'age_band' => 'Age-band pricing',
            'licensing_referral' => 'Licensing authority referral',
            'scheme_exclusion' => 'Scheme exclusion',
            'premium_band' => 'Premium band',
            'adjustment' => 'Discount or increase',
            default => $this->rule_type,
        };
    }
}
