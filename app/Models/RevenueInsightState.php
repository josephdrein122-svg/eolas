<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'fingerprint', 'kind', 'status', 'user_id', 'note'])]
class RevenueInsightState extends Model
{
    use BelongsToBrand, HasUlids;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
