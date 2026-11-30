<?php

namespace App\Models;

use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'insurer_id', 'product_code', 'name', 'insurer_label', 'scheme_label', 'email_code',
    'setup_instruction', 'contact_numbers', 'contact_emails', 'contacts_restricted',
    'override_notes', 'processing', 'commission', 'benefits', 'details', 'review_notes',
    'source_sheet', 'source_column', 'source_key', 'review_status', 'status', 'updated_by',
])]
class InsurerMatrixEntry extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'contacts_restricted' => 'boolean',
            'details' => 'array',
            'review_notes' => 'array',
            'status' => RecordStatus::class,
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function rules(): HasMany
    {
        return $this->hasMany(InsurerAppetiteRule::class);
    }

    public function audits(): HasMany
    {
        return $this->hasMany(InsurerMatrixAudit::class);
    }

    public function quoteRecipients(): HasMany
    {
        return $this->hasMany(InsurerQuoteRecipient::class);
    }

    public function schemeDocuments(): HasMany
    {
        return $this->hasMany(InsurerSchemeDocument::class);
    }

    public function displayName(): string
    {
        if (filled($this->scheme_label) && filled($this->insurer_label)) {
            return $this->insurer_label.' — '.$this->scheme_label;
        }

        return $this->name;
    }
}
