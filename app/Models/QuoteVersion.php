<?php

namespace App\Models;

use App\Enums\QuoteStatus;
use Database\Factories\QuoteVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['quotation_id', 'version_number', 'status', 'proposal_data', 'gross_premium', 'net_premium', 'ipt', 'commission', 'fees', 'broker_fee', 'total', 'created_by'])]
class QuoteVersion extends Model
{
    /** @use HasFactory<QuoteVersionFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => QuoteStatus::class,
            'proposal_data' => 'array',
            'gross_premium' => 'decimal:2',
            'net_premium' => 'decimal:2',
            'ipt' => 'decimal:2',
            'commission' => 'decimal:2',
            'fees' => 'decimal:2',
            'broker_fee' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(InsurerQuoteOption::class);
    }
}
