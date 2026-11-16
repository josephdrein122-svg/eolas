<?php

namespace App\Models;

use App\Enums\AgreementCategory;
use App\Enums\AgreementStatus;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'product_id', 'insurer_id', 'scheme_id', 'category', 'name', 'description',
    'authority_source', 'insurer_contact', 'reference', 'channel', 'transaction_type',
    'rate_summary', 'execution_state', 'applies_to_premium', 'status', 'effective_from',
    'effective_until', 'review_date', 'created_by', 'approved_by', 'approved_at',
    'published_by', 'published_at',
])]
class InsurerAgreement extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'category' => AgreementCategory::class,
            'status' => AgreementStatus::class,
            'applies_to_premium' => 'boolean',
            'effective_from' => 'date',
            'effective_until' => 'date',
            'review_date' => 'date',
            'approved_at' => 'datetime',
            'published_at' => 'datetime',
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

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCurrent(Builder $query): Builder
    {
        $today = now()->toDateString();

        return $query
            ->where('status', AgreementStatus::Published)
            ->where(function (Builder $dates) use ($today): void {
                $dates->whereNull('effective_from')->orWhere('effective_from', '<=', $today);
            })
            ->where(function (Builder $dates) use ($today): void {
                $dates->whereNull('effective_until')->orWhere('effective_until', '>=', $today);
            });
    }
}
