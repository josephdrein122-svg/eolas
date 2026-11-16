<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'user_id', 'product_name', 'objection_category', 'model', 'helpful', 'note'])]
class AiCoachFeedback extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'helpful' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
