<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use App\Models\Concerns\RecordsActors;
use Database\Factories\PropertyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'customer_id', 'line_1', 'line_2', 'city', 'county', 'postcode', 'country', 'property_type', 'rebuild_value', 'data', 'status', 'created_by', 'updated_by'])]
class Property extends Model
{
    /** @use HasFactory<PropertyFactory> */
    use BelongsToBrand, HasFactory, HasUlids, RecordsActors;

    protected function casts(): array
    {
        return [
            'rebuild_value' => 'decimal:2',
            'data' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
