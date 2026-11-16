<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use App\Models\Concerns\RecordsActors;
use Database\Factories\VehicleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'customer_id', 'registration', 'make', 'model', 'year', 'fuel', 'value', 'use', 'data', 'status', 'created_by', 'updated_by'])]
class Vehicle extends Model
{
    /** @use HasFactory<VehicleFactory> */
    use BelongsToBrand, HasFactory, HasUlids, RecordsActors;

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'data' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
