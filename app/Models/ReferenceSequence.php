<?php

namespace App\Models;

use Database\Factories\ReferenceSequenceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'type', 'current'])]
class ReferenceSequence extends Model
{
    /** @use HasFactory<ReferenceSequenceFactory> */
    use HasFactory, HasUlids;

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }
}
