<?php

namespace App\Models;

use Database\Factories\CustomerMatchCandidateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['customer_id', 'matched_customer_id', 'score', 'reasons', 'status', 'resolved_by'])]
class CustomerMatchCandidate extends Model
{
    /** @use HasFactory<CustomerMatchCandidateFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'reasons' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function matchedCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'matched_customer_id');
    }
}
