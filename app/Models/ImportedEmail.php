<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'external_message_id', 'thread_id', 'direction', 'sender_name', 'sender_email',
    'recipients', 'subject', 'sent_at', 'received_at', 'body', 'attachments', 'import_source',
    'import_status', 'quotation_id', 'suggested_quotation_id', 'underwriter_organisation_id',
    'contains_instruction', 'imported_by', 'retain_until',
])]
class ImportedEmail extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'recipients' => 'array',
            'attachments' => 'array',
            'sent_at' => 'datetime',
            'received_at' => 'datetime',
            'contains_instruction' => 'boolean',
            'retain_until' => 'date',
        ];
    }

    public function classifications(): HasMany
    {
        return $this->hasMany(EmailClassification::class);
    }

    public function extractions(): HasMany
    {
        return $this->hasMany(EmailExtraction::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ImportedEmailEvent::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function suggestedQuotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class, 'suggested_quotation_id');
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(UnderwriterOrganisation::class, 'underwriter_organisation_id');
    }
}
