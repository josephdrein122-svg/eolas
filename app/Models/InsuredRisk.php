<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Database\Factories\InsuredRiskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'customer_id', 'type', 'label', 'vehicle_id', 'property_id', 'data', 'status'])]
class InsuredRisk extends Model
{
    /** @use HasFactory<InsuredRiskFactory> */
    use BelongsToBrand, HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'data' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
