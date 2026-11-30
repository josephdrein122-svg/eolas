<?php

namespace App\Models;

use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'insurer_matrix_entry_id', 'name', 'email', 'status'])]
class InsurerQuoteRecipient extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => RecordStatus::class,
        ];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(InsurerMatrixEntry::class, 'insurer_matrix_entry_id');
    }
}
