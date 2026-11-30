<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'brand_id', 'quotation_id', 'quote_version_id', 'insurer_quote_selection_id',
    'customer_id', 'user_id', 'amount', 'currency', 'status', 'transaction_reference',
    'idempotency_key', 'simulated', 'snapshot',
])]
class SimulatedPayment extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'simulated' => 'boolean',
            'snapshot' => 'array',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function policy(): HasOne
    {
        return $this->hasOne(InsurancePolicy::class, 'simulated_payment_id');
    }

    public function selection(): BelongsTo
    {
        return $this->belongsTo(InsurerQuoteSelection::class, 'insurer_quote_selection_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function succeeded(): bool
    {
        return $this->status === 'succeeded' && $this->simulated === true;
    }
}
