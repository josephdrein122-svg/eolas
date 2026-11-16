<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'quotation_id', 'quote_version_id', 'kind', 'status', 'operation',
    'provider_reference', 'returned_reference', 'outcome', 'error_message',
    'initiated_by', 'occurred_at', 'superseded_at',
])]
class PrivateCarMarketAction extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'outcome' => 'array',
            'occurred_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(QuoteVersion::class, 'quote_version_id');
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    public function label(): string
    {
        return match ($this->kind.'|'.$this->status) {
            'broker_transfer|confirmed' => 'Sent to Broker — Confirmed',
            'broker_transfer|not_authorised' => 'Not sent — transfer contract not verified',
            'broker_transfer|provider_unavailable' => 'Not sent — provider unavailable',
            'broker_transfer|failed' => 'Transfer failed',
            'broker_transfer|delivered' => 'Delivered — not a bound policy',
            'broker_transfer|queued' => 'Queued — not delivered',
            'broker_transfer|undeliverable' => 'Undeliverable',
            'broker_transfer|investigation' => 'Requires investigation',
            'broker_transfer|ready' => 'Ready — not sent',
            'aggregator|not_connected' => 'Aggregator integration not connected',
            'open_gi_rate|not_authorised' => 'Open GI rating is not authorised',
            'opinion|recorded' => 'Eòlas Opinion recorded',
            'opinion_exception|granted' => 'Manager exception — not a confirmed transfer',
            default => ucfirst(str_replace('_', ' ', $this->status)),
        };
    }
}
