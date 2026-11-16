<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use App\Models\Concerns\RecordsActors;
use Database\Factories\ClaimFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'customer_id', 'policy_id', 'reference', 'type', 'status', 'summary', 'opened_on', 'created_by', 'updated_by'])]
class Claim extends Model
{
    /** @use HasFactory<ClaimFactory> */
    use BelongsToBrand, HasFactory, HasUlids, RecordsActors;

    protected function casts(): array
    {
        return [
            'opened_on' => 'date',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(InsurancePolicy::class, 'policy_id');
    }
}
