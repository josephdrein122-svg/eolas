<?php

namespace App\Models;

use Database\Factories\LegalEntityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'company_number', 'fca_number', 'address_line_1', 'address_line_2', 'city', 'county', 'postcode', 'country', 'status'])]
class LegalEntity extends Model
{
    /** @use HasFactory<LegalEntityFactory> */
    use HasFactory, HasUlids;

    public function brands(): HasMany
    {
        return $this->hasMany(Brand::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }
}
