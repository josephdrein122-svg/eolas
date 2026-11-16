<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'underwriter_submission_id', 'quotation_id', 'uploaded_by',
    'original_name', 'disk', 'path', 'mime', 'size',
])]
class UnderwriterDocument extends Model
{
    use BelongsToBrand, HasUlids;

    public function submission(): BelongsTo
    {
        return $this->belongsTo(UnderwriterSubmission::class, 'underwriter_submission_id');
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
