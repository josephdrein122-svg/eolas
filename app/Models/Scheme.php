<?php

namespace App\Models;

use App\Enums\RecordStatus;
use Database\Factories\SchemeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['insurer_id', 'product_id', 'name', 'code', 'status'])]
class Scheme extends Model
{
    /** @use HasFactory<SchemeFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => RecordStatus::class,
        ];
    }

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
