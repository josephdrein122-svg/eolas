<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'brand_id', 'microsoft_mailbox_connection_id', 'graph_message_id', 'internet_message_id',
    'graph_conversation_id', 'in_reply_to', 'references_header', 'from_name', 'from_address',
    'to_addresses', 'cc_addresses', 'subject', 'received_at', 'body_text', 'body_html',
    'has_attachments', 'match_status', 'match_basis', 'sender_verified', 'review_note', 'suggested_quotation_id',
    'suggested_insurer_matrix_entry_id', 'quotation_id', 'insurer_matrix_entry_id',
    'underwriter_submission_id', 'insurer_shortlist_item_id', 'email_message_id', 'task_id',
    'linked_by', 'linked_at', 'manual_reason', 'removed_at',
])]
class MailboxMessage extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'to_addresses' => 'array',
            'cc_addresses' => 'array',
            'received_at' => 'datetime',
            'has_attachments' => 'boolean',
            'removed_at' => 'datetime',
            'linked_at' => 'datetime',
        ];
    }

    public function senderIsVerified(): bool
    {
        if ($this->sender_verified === null) {
            return $this->match_status === 'linked';
        }

        return (bool) $this->sender_verified;
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(MicrosoftMailboxConnection::class, 'microsoft_mailbox_connection_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(MailboxAttachment::class);
    }

    public function suggestedQuotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class, 'suggested_quotation_id');
    }

    public function suggestedEntry(): BelongsTo
    {
        return $this->belongsTo(InsurerMatrixEntry::class, 'suggested_insurer_matrix_entry_id');
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(InsurerMatrixEntry::class, 'insurer_matrix_entry_id');
    }

    public function underwriterSubmission(): BelongsTo
    {
        return $this->belongsTo(UnderwriterSubmission::class);
    }

    public function emailMessage(): BelongsTo
    {
        return $this->belongsTo(EmailMessage::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function responseExtraction(): HasOne
    {
        return $this->hasOne(InsurerResponseExtraction::class);
    }

    public function linkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'linked_by');
    }
}
