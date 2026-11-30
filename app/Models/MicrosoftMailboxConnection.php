<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'mailbox', 'tenant_id', 'microsoft_user_id', 'access_token', 'refresh_token', 'granted_scopes',
    'access_token_expires_at', 'delta_link', 'status', 'last_synced_at', 'last_attempted_at',
    'last_error', 'connected_by', 'disconnected_at',
])]
class MicrosoftMailboxConnection extends Model
{
    use BelongsToBrand, HasUlids;

    protected $hidden = [
        'access_token',
        'refresh_token',
        'delta_link',
    ];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'access_token_expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'last_attempted_at' => 'datetime',
            'disconnected_at' => 'datetime',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(MailboxMessage::class);
    }

    public function connected(): bool
    {
        return $this->status === 'connected' && filled($this->refresh_token);
    }

    public function canSync(): bool
    {
        return in_array($this->status, ['connected', 'error'], true) && filled($this->refresh_token);
    }

    public function mailSendGranted(): bool
    {
        $scopes = preg_split('/\s+/', strtolower((string) $this->granted_scopes)) ?: [];

        return in_array('mail.send', $scopes, true)
            || in_array('https://graph.microsoft.com/mail.send', $scopes, true);
    }
}
