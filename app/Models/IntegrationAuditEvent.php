<?php

namespace App\Models;

use App\Enums\IntegrationProvider;
use Database\Factories\IntegrationAuditEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['integration_connection_id', 'provider', 'operation', 'status', 'request_meta', 'response_meta', 'duration_ms', 'error_message', 'occurred_at'])]
class IntegrationAuditEvent extends Model
{
    /** @use HasFactory<IntegrationAuditEventFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'provider' => IntegrationProvider::class,
            'request_meta' => 'array',
            'response_meta' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(IntegrationConnection::class, 'integration_connection_id');
    }
}
