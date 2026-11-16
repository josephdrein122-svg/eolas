<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'underwriter_organisation_id', 'product_id', 'risk_appetite',
    'sporting_occupations', 'vehicle_categories', 'geographical_rules',
    'special_instructions', 'preferred_submission_method', 'last_verified_on',
])]
class UnderwriterAppetite extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'last_verified_on' => 'date',
        ];
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(UnderwriterOrganisation::class, 'underwriter_organisation_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
