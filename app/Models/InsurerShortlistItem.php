<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'quotation_id', 'insurer_matrix_entry_id', 'placement', 'removal_reason',
    'draft_to', 'draft_cc', 'draft_subject', 'draft_body', 'draft_status',
    'draft_prepared_by', 'draft_prepared_at', 'draft_edited_at', 'draft_risk_hash', 'draft_document_ids',
])]
class InsurerShortlistItem extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'draft_prepared_at' => 'datetime',
            'draft_edited_at' => 'datetime',
            'draft_document_ids' => 'array',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(InsurerMatrixEntry::class, 'insurer_matrix_entry_id');
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'draft_prepared_by');
    }

    public function emails(): HasMany
    {
        return $this->hasMany(EmailMessage::class)->latest()->orderByDesc('id');
    }

    public function hasDraft(): bool
    {
        return filled($this->draft_to) || filled($this->draft_subject) || filled($this->draft_body);
    }
}
