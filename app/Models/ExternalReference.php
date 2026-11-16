<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Database\Factories\ExternalReferenceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable(['brand_id', 'referenceable_type', 'referenceable_id', 'system', 'external_type', 'external_id', 'metadata'])]
class ExternalReference extends Model
{
    /** @use HasFactory<ExternalReferenceFactory> */
    use BelongsToBrand, HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    public function referenceable(): MorphTo
    {
        return $this->morphTo();
    }
}
