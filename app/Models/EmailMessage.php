<?php

namespace App\Models;

use Database\Factories\EmailMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'conversation_id', 'insurer_shortlist_item_id', 'insurer_matrix_entry_id', 'esign_pack_id', 'initiated_by',
    'direction', 'from_address', 'to_addresses', 'cc_addresses', 'subject', 'body', 'status',
    'method', 'provider_message_id', 'error', 'document_ids', 'document_snapshot', 'content_hash',
    'sent_at', 'handed_off_at', 'failed_at',
])]
class EmailMessage extends Model
{
    /** @use HasFactory<EmailMessageFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'to_addresses' => 'array',
            'cc_addresses' => 'array',
            'document_ids' => 'array',
            'document_snapshot' => 'array',
            'sent_at' => 'datetime',
            'handed_off_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function shortlistItem(): BelongsTo
    {
        return $this->belongsTo(InsurerShortlistItem::class, 'insurer_shortlist_item_id');
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }
}
