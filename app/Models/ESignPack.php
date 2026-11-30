<?php

namespace App\Models;

use App\Enums\ESignPackStatus;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'quotation_id', 'customer_id', 'version_number', 'reference', 'status',
    'risk_hash', 'snapshot', 'document_ids', 'created_by', 'signed_at', 'signatory_name',
    'correction_reason', 'signature_document_id', 'signed_document_id', 'evidence',
])]
class ESignPack extends Model
{
    use BelongsToBrand, HasUlids;

    protected $table = 'esign_packs';

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'document_ids' => 'array',
            'evidence' => 'array',
            'version_number' => 'integer',
            'signed_at' => 'datetime',
            'status' => ESignPackStatus::class,
        ];
    }

    public function statusLabel(): string
    {
        $facts = is_array($this->snapshot['facts'] ?? null) ? $this->snapshot['facts'] : [];

        if ($this->status === ESignPackStatus::Signed && ($this->snapshot['test_delivery'] ?? false) === true) {
            return 'Test signature recorded';
        }

        if ($this->status === ESignPackStatus::Signed && ($facts['journey'] ?? null) === 'customer_quotation_acceptance') {
            return 'Customer accepted quotation — Awaiting policy arrangement';
        }

        return $this->status instanceof ESignPackStatus ? $this->status->label() : (string) $this->status;
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function accessTokens(): HasMany
    {
        return $this->hasMany(ESignAccessToken::class, 'esign_pack_id');
    }

    public function signatureDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'signature_document_id');
    }

    public function signedDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'signed_document_id');
    }
}
