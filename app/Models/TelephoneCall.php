<?php

namespace App\Models;

use Database\Factories\TelephoneCallFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['conversation_id', 'direction', 'from_number', 'to_number', 'outcome', 'duration_seconds', 'notes', 'started_at', 'ended_at'])]
class TelephoneCall extends Model
{
    /** @use HasFactory<TelephoneCallFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
