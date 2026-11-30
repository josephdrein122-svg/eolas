<?php

namespace App\Models;

use App\Enums\CommunicationChannel;
use App\Models\Concerns\BelongsToBrand;
use Database\Factories\ConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['brand_id', 'customer_id', 'quotation_id', 'insurer_matrix_entry_id', 'subject', 'channel', 'status', 'assigned_user_id'])]
class Conversation extends Model
{
    /** @use HasFactory<ConversationFactory> */
    use BelongsToBrand, HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'channel' => CommunicationChannel::class,
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(InsurerMatrixEntry::class, 'insurer_matrix_entry_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(CommunicationParticipant::class);
    }

    public function emails(): HasMany
    {
        return $this->hasMany(EmailMessage::class);
    }

    public function calls(): HasMany
    {
        return $this->hasMany(TelephoneCall::class);
    }

    public function smsMessages(): HasMany
    {
        return $this->hasMany(SmsMessage::class);
    }
}
