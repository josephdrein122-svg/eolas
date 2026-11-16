<?php

namespace App\Models;

use Database\Factories\CommunicationAuditEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'conversation_id', 'message_type', 'message_id', 'event', 'actor_id', 'metadata', 'occurred_at'])]
class CommunicationAuditEvent extends Model
{
    /** @use HasFactory<CommunicationAuditEventFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
