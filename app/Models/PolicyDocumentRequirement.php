<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'policy_id', 'quotation_id', 'customer_id', 'task_id', 'document_id',
    'kind', 'driver_key', 'driver_name', 'label', 'due_on', 'received_at',
])]
class PolicyDocumentRequirement extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'due_on' => 'date',
            'received_at' => 'datetime',
        ];
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(InsurancePolicy::class, 'policy_id');
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function received(): bool
    {
        return $this->document_id !== null;
    }
}
