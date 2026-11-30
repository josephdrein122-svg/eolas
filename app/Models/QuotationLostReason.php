<?php

namespace App\Models;

use App\Enums\LostReason;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'quotation_id', 'user_id', 'reason', 'notes'])]
class QuotationLostReason extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'reason' => LostReason::class,
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
