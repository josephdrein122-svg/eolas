<?php

namespace App\Models;

use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'quotation_id', 'quote_version_id', 'underwriter_organisation_id', 'underwriter_contact_id',
    'assigned_user_id', 'task_id', 'created_by', 'status', 'recipient_email', 'delivery_evidence', 'submitted_on', 'follow_up_on',
    'subject', 'body', 'presentation', 'missing',
])]
class UnderwriterSubmission extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => UnderwriterSubmissionStatus::class,
            'submitted_on' => 'date',
            'follow_up_on' => 'date',
            'presentation' => 'array',
            'missing' => 'array',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function mailboxMessages(): HasMany
    {
        return $this->hasMany(MailboxMessage::class, 'underwriter_submission_id')->latest('received_at');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(QuoteVersion::class, 'quote_version_id');
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(UnderwriterOrganisation::class, 'underwriter_organisation_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(UnderwriterContact::class, 'underwriter_contact_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(UnderwriterDocument::class);
    }

    public function responses(): HasMany
    {
        return $this->hasMany(UnderwriterResponse::class)->orderBy('sequence');
    }

    public function daysWaiting(): ?int
    {
        if ($this->submitted_on === null || ! $this->status->isOpen()) {
            return null;
        }

        return (int) $this->submitted_on->startOfDay()->diffInDays(now()->startOfDay());
    }
}
