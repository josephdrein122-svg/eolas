<?php

namespace App\Models;

use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'insurer_id', 'name', 'kind', 'risk_appetite', 'occupations',
    'vehicle_categories', 'geographical_restrictions', 'referral_conditions',
    'preferred_presentation', 'typical_response_time', 'special_arrangements',
    'information_source', 'information_confirmed_on', 'status',
])]
class UnderwriterOrganisation extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'information_confirmed_on' => 'date',
            'status' => RecordStatus::class,
        ];
    }

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(UnderwriterContact::class);
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'underwriter_organisation_product');
    }

    public function appetites(): HasMany
    {
        return $this->hasMany(UnderwriterAppetite::class);
    }
}
