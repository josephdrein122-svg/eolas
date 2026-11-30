<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['mailbox_message_id', 'graph_attachment_id', 'name', 'content_type', 'size', 'is_inline', 'document_id', 'download_error', 'downloaded_at'])]
class MailboxAttachment extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'is_inline' => 'boolean',
            'downloaded_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(MailboxMessage::class, 'mailbox_message_id');
    }
}
