<?php

namespace App\Models;

use App\Enums\InsurerExtractionStatus;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'mailbox_message_id', 'quotation_id', 'underwriter_submission_id', 'status',
    'unverified_sender', 'response_type', 'firmness', 'basis', 'historical', 'decision', 'options', 'original_options',
    'warnings', 'explanation', 'figure_source', 'acceptance_source', 'review_notes', 'verification_evidence', 'decision_note', 'provider', 'model',
    'extracted_by', 'edited_by', 'edited_at', 'decided_by', 'decided_at',
])]
class InsurerResponseExtraction extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => InsurerExtractionStatus::class,
            'unverified_sender' => 'boolean',
            'historical' => 'boolean',
            'options' => 'array',
            'original_options' => 'array',
            'warnings' => 'array',
            'edited_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(MailboxMessage::class, 'mailbox_message_id');
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(UnderwriterSubmission::class, 'underwriter_submission_id');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
