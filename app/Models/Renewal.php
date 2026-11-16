<?php

namespace App\Models;

use App\Enums\RenewalStatus;
use App\Models\Concerns\BelongsToBrand;
use Database\Factories\RenewalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['policy_id', 'brand_id', 'status', 'renewal_date', 'quoted_premium', 'assigned_user_id'])]
class Renewal extends Model
{
    /** @use HasFactory<RenewalFactory> */
    use BelongsToBrand, HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => RenewalStatus::class,
            'renewal_date' => 'date',
            'quoted_premium' => 'decimal:2',
        ];
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(InsurancePolicy::class, 'policy_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }
}
