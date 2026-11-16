<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['insurer_instruction_id', 'user_id', 'acknowledged_at'])]
class InsurerInstructionAcknowledgement extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'acknowledged_at' => 'datetime',
        ];
    }

    public function instruction(): BelongsTo
    {
        return $this->belongsTo(InsurerInstruction::class, 'insurer_instruction_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
