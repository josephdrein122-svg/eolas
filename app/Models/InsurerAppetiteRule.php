<?php

namespace App\Models;

use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'insurer_matrix_entry_id', 'product_code', 'category', 'operator', 'value',
    'outcome', 'explanation', 'source_text', 'applies_when', 'effective_on', 'source_key',
    'review_status', 'status', 'updated_by',
])]
class InsurerAppetiteRule extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'applies_when' => 'array',
            'effective_on' => 'date',
            'status' => RecordStatus::class,
        ];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(InsurerMatrixEntry::class, 'insurer_matrix_entry_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
