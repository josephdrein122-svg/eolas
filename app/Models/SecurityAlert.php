<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'alert_type', 'severity', 'title', 'description', 'status', 'user_id', 'email',
    'ip_address', 'matching_event_count', 'resolved_at',
])]
class SecurityAlert extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['OPEN', 'INVESTIGATING'], true);
    }
}
