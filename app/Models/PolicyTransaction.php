<?php

namespace App\Models;

use Database\Factories\PolicyTransactionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['policy_id', 'policy_version_id', 'type', 'effective_date', 'gross_premium', 'ipt', 'commission', 'fees', 'net_amount', 'description', 'created_by'])]
class PolicyTransaction extends Model
{
    /** @use HasFactory<PolicyTransactionFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'gross_premium' => 'decimal:2',
            'ipt' => 'decimal:2',
            'commission' => 'decimal:2',
            'fees' => 'decimal:2',
            'net_amount' => 'decimal:2',
        ];
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(InsurancePolicy::class, 'policy_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(PolicyVersion::class, 'policy_version_id');
    }
}
