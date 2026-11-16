<?php

namespace App\Models;

use App\Enums\RuleAuthority;
use App\Enums\RuleKind;
use App\Enums\RuleStatus;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'family_id', 'version', 'product_id', 'insurer_id', 'scheme_id', 'supersedes_id',
    'kind', 'name', 'description', 'authority', 'channel', 'transaction_type', 'risk_category',
    'calculation_basis', 'value', 'maximum_amount', 'postcode_scope', 'postcode_pattern', 'outcome',
    'eligibility_operator', 'eligibility_value', 'eligibility_value_to', 'application_method',
    'applies_to_quote', 'allows_override', 'needs_compliance', 'priority', 'status',
    'approval_evidence', 'authority_evidence', 'reason', 'effective_from', 'effective_until',
    'created_by', 'validated_at', 'approved_by', 'approved_at', 'compliance_approved_by',
    'compliance_approved_at', 'published_by', 'published_at',
])]
class CommercialRule extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'kind' => RuleKind::class,
            'authority' => RuleAuthority::class,
            'status' => RuleStatus::class,
            'value' => 'decimal:2',
            'maximum_amount' => 'decimal:2',
            'applies_to_quote' => 'boolean',
            'allows_override' => 'boolean',
            'needs_compliance' => 'boolean',
            'effective_from' => 'date',
            'effective_until' => 'date',
            'validated_at' => 'datetime',
            'approved_at' => 'datetime',
            'compliance_approved_at' => 'datetime',
            'published_at' => 'datetime',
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

    public function isCurrentOn(string $date): bool
    {
        $starts = $this->effective_from === null || $this->effective_from->toDateString() <= $date;
        $ends = $this->effective_until === null || $this->effective_until->toDateString() >= $date;

        return $starts && $ends;
    }
}
