<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['ip_address', 'user_id', 'reason', 'blocked_until', 'active', 'blocked_by'])]
class SecurityBlock extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'blocked_until' => 'datetime',
            'active' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('active', true)->where(function (Builder $query): void {
            $query->whereNull('blocked_until')->orWhere('blocked_until', '>', now());
        });
    }
}
