<?php

namespace App\Models;

use Database\Factories\CommunicationParticipantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['conversation_id', 'participant_type', 'participant_id', 'name', 'address', 'role'])]
class CommunicationParticipant extends Model
{
    /** @use HasFactory<CommunicationParticipantFactory> */
    use HasFactory, HasUlids;

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
