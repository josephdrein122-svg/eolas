<?php

namespace App\Models;

use App\Enums\InstructionCategory;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'product_id', 'insurer_id', 'scheme_id', 'supersedes_id', 'category',
    'title', 'body', 'pinned', 'requires_acknowledgement', 'status', 'effective_from',
    'effective_until', 'review_date', 'created_by',
])]
class InsurerInstruction extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'category' => InstructionCategory::class,
            'pinned' => 'boolean',
            'requires_acknowledgement' => 'boolean',
            'effective_from' => 'date',
            'effective_until' => 'date',
            'review_date' => 'date',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class);
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(Scheme::class);
    }

    public function acknowledgements(): HasMany
    {
        return $this->hasMany(InsurerInstructionAcknowledgement::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeVisible(Builder $query): Builder
    {
        $today = now()->toDateString();

        return $query
            ->where('status', 'active')
            ->where(function (Builder $dates) use ($today): void {
                $dates->whereNull('effective_from')->orWhere('effective_from', '<=', $today);
            })
            ->where(function (Builder $dates) use ($today): void {
                $dates->whereNull('effective_until')->orWhere('effective_until', '>=', $today);
            });
    }
}
