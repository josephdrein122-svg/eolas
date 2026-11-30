<?php

namespace App\Models;

use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Concerns\BelongsToBrand;
use App\Support\Money;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'underwriter_submission_id', 'mailbox_message_id', 'option_key', 'verification', 'sequence', 'status',
    'insurer_name', 'underwriter_name', 'premium', 'premium_before_ipt', 'ipt', 'ipt_included', 'insurer_fee', 'broker_fee',
    'compulsory_excess', 'voluntary_excess', 'total_excess', 'cover_type', 'conditions', 'exclusions', 'valid_until',
    'underwriter_reference', 'notes', 'recorded_by',
])]
class UnderwriterResponse extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => UnderwriterSubmissionStatus::class,
            'option_key' => 'integer',
            'ipt_included' => 'boolean',
            'premium' => 'decimal:2',
            'premium_before_ipt' => 'decimal:2',
            'ipt' => 'decimal:2',
            'insurer_fee' => 'decimal:2',
            'broker_fee' => 'decimal:2',
            'compulsory_excess' => 'decimal:2',
            'voluntary_excess' => 'decimal:2',
            'total_excess' => 'decimal:2',
            'valid_until' => 'date',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(UnderwriterSubmission::class, 'underwriter_submission_id');
    }

    public function mailboxMessage(): BelongsTo
    {
        return $this->belongsTo(MailboxMessage::class, 'mailbox_message_id');
    }

    public function insurerTotal(): ?string
    {
        if ($this->premium === null) {
            return null;
        }

        if ($this->ipt_included) {
            return Money::sum($this->premium, $this->insurer_fee);
        }

        return Money::sum($this->premium, $this->ipt, $this->insurer_fee);
    }

    public function totalPayable(): ?string
    {
        $insurer = $this->insurerTotal();

        if ($insurer === null) {
            return null;
        }

        return $this->broker_fee === null ? $insurer : Money::sum($insurer, $this->broker_fee);
    }
}
