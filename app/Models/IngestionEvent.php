<?php

namespace App\Models;

use App\Enums\IngestionEventType;
use App\Enums\IngestionStatus;
use App\Enums\IntegrationProvider;
use App\Enums\ReconciliationStatus;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'provider', 'event_type', 'external_event_id', 'status', 'reconciliation_status',
    'source_website', 'sales_channel', 'payload', 'error_message', 'brooms_status',
    'customer_id', 'quotation_id', 'policy_id', 'attempt_count', 'processed_at',
])]
class IngestionEvent extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'provider' => IntegrationProvider::class,
            'event_type' => IngestionEventType::class,
            'status' => IngestionStatus::class,
            'reconciliation_status' => ReconciliationStatus::class,
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(InsurancePolicy::class, 'policy_id');
    }
}
