<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'permitted', 'manager_limit', 'director_limit', 'director_required_above',
    'monthly_budget', 'prohibited_products', 'prohibited_schemes', 'reason_required',
    'finance_approval_required', 'updated_by',
])]
class BrokerLossPolicy extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'permitted' => 'boolean',
            'manager_limit' => 'decimal:2',
            'director_limit' => 'decimal:2',
            'director_required_above' => 'decimal:2',
            'monthly_budget' => 'decimal:2',
            'prohibited_products' => 'array',
            'prohibited_schemes' => 'array',
            'reason_required' => 'boolean',
            'finance_approval_required' => 'boolean',
        ];
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public static function settings(string $brandId): self
    {
        return static::query()->where('brand_id', $brandId)->first() ?? new static([
            'brand_id' => $brandId,
            'permitted' => false,
            'reason_required' => true,
            'finance_approval_required' => false,
            'prohibited_products' => [],
            'prohibited_schemes' => [],
        ]);
    }
}
