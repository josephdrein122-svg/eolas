<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'user_id', 'state', 'code_verifier', 'expires_at', 'consumed_at'])]
class MicrosoftOauthState extends Model
{
    use HasUlids;

    protected $hidden = [
        'code_verifier',
    ];

    protected function casts(): array
    {
        return [
            'code_verifier' => 'encrypted',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function usable(): bool
    {
        return $this->consumed_at === null && $this->expires_at->isFuture();
    }
}
