<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'scope', 'scope_key', 'team_id', 'role_id', 'user_id', 'product_codes',
    'manual_quotes', 'amend_broker_fees', 'max_fixed_discount', 'max_percent_discount',
    'max_fee_waiver', 'max_price_increase', 'request_overrides', 'approve_referrals',
    'activate_pricing_rules', 'view_commission', 'authorise_quotes', 'created_by', 'updated_by',
])]
class SalesAuthority extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'product_codes' => 'array',
            'manual_quotes' => 'boolean',
            'amend_broker_fees' => 'boolean',
            'max_fixed_discount' => 'decimal:2',
            'max_percent_discount' => 'decimal:2',
            'max_fee_waiver' => 'decimal:2',
            'max_price_increase' => 'decimal:2',
            'request_overrides' => 'boolean',
            'approve_referrals' => 'boolean',
            'activate_pricing_rules' => 'boolean',
            'view_commission' => 'boolean',
            'authorise_quotes' => 'boolean',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function audits(): HasMany
    {
        return $this->hasMany(SalesAuthorityAudit::class);
    }

    public function label(): string
    {
        return match ($this->scope) {
            'user' => 'Agent '.$this->user?->name,
            'role' => 'Role '.$this->role?->name,
            'team' => 'Team '.$this->team?->name,
            default => 'Brand default',
        };
    }
}
