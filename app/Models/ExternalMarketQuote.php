<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'quotation_id', 'quote_version_id', 'customer_id', 'slot', 'insurer_name',
    'custom_insurer_name',
    'annual_premium', 'compulsory_excess', 'voluntary_excess', 'total_excess', 'cover_type',
    'quote_reference', 'quoted_on', 'valid_until', 'exclusions', 'notes', 'source', 'recorded_by',
])]
class ExternalMarketQuote extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'annual_premium' => 'decimal:2',
            'compulsory_excess' => 'decimal:2',
            'voluntary_excess' => 'decimal:2',
            'total_excess' => 'decimal:2',
            'quoted_on' => 'date',
            'valid_until' => 'date',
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

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function displayInsurer(): string
    {
        $custom = trim((string) $this->custom_insurer_name);

        return $custom !== '' ? $custom : (string) $this->insurer_name;
    }

    public function sourceLabel(): string
    {
        return 'Aggregator — manually recorded';
    }

    public function sourceCompact(): string
    {
        return 'Agg';
    }
}
