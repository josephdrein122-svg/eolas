<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'user_id', 'status', 'product_code', 'stored_path', 'uploaded', 'processed',
    'classified', 'needs_review', 'duplicates', 'unsupported', 'errors', 'verified_records', 'notes',
])]
class EmailImportBatch extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'notes' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
