<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Database\Factories\AiConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['brand_id', 'user_id', 'customer_id', 'title', 'status'])]
class AiConversation extends Model
{
    /** @use HasFactory<AiConversationFactory> */
    use BelongsToBrand, HasFactory, HasUlids;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AiMessage::class)->orderBy('created_at');
    }

    public function proposedActions(): HasMany
    {
        return $this->hasMany(AiProposedAction::class);
    }
}
