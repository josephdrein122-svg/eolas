<?php

namespace App\Models;

use App\Enums\AiProposedActionStatus;
use Database\Factories\AiProposedActionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['ai_conversation_id', 'ai_message_id', 'action_type', 'payload', 'status', 'decision_note', 'decided_by', 'decided_at'])]
class AiProposedAction extends Model
{
    /** @use HasFactory<AiProposedActionFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'status' => AiProposedActionStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(AiMessage::class, 'ai_message_id');
    }
}
