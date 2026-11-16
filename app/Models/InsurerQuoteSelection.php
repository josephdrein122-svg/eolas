<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'quotation_id', 'quote_version_id', 'insurer_quote_option_id',
    'insurer_name', 'annual_premium', 'excess', 'snapshot', 'selected_by', 'selected_at', 'superseded_at',
])]
class InsurerQuoteSelection extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'annual_premium' => 'decimal:2',
            'excess' => 'decimal:2',
            'snapshot' => 'array',
            'selected_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(QuoteVersion::class, 'quote_version_id');
    }

    public function option(): BelongsTo
    {
        return $this->belongsTo(InsurerQuoteOption::class, 'insurer_quote_option_id');
    }

    public function selector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'selected_by');
    }

    public function needsReview(): bool
    {
        return ($this->snapshot['needs_review'] ?? false) === true;
    }
}
