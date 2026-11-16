<?php

namespace App\Models;

use App\Enums\EmailCategory;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'imported_email_id', 'category', 'validation_status', 'reviewed_by', 'reviewed_at'])]
class EmailClassification extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'category' => EmailCategory::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function email(): BelongsTo
    {
        return $this->belongsTo(ImportedEmail::class, 'imported_email_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
