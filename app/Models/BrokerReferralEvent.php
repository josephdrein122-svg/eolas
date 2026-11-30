<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'broker_referral_id', 'user_id', 'action', 'notes', 'before', 'after'])]
class BrokerReferralEvent extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
        ];
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(BrokerReferral::class, 'broker_referral_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
