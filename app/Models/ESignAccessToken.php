<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'esign_pack_id', 'token_hash', 'code_hash', 'verification_channel', 'document_hashes',
    'expires_at', 'code_expires_at', 'revoked_at', 'verified_at', 'used_at', 'failed_attempts', 'created_by',
])]
class ESignAccessToken extends Model
{
    use HasUlids;

    protected $table = 'esign_access_tokens';

    protected function casts(): array
    {
        return [
            'document_hashes' => 'array',
            'expires_at' => 'datetime',
            'code_expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'verified_at' => 'datetime',
            'used_at' => 'datetime',
            'failed_attempts' => 'integer',
        ];
    }

    public function pack(): BelongsTo
    {
        return $this->belongsTo(ESignPack::class, 'esign_pack_id');
    }

    public function open(): bool
    {
        return $this->revoked_at === null
            && $this->used_at === null
            && $this->expires_at !== null
            && $this->expires_at->isFuture();
    }
}
