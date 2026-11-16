<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'historical_market_quote_id', 'imported_email_id', 'underwriter_organisation_id',
    'sequence', 'outcome', 'insurer_name', 'underwriter_name', 'premium', 'ipt', 'insurer_fee',
    'broker_fee', 'compulsory_excess', 'voluntary_excess', 'cover_type', 'conditions', 'exclusions',
    'underwriter_reference', 'quoted_on', 'valid_until', 'include_in_intelligence',
    'confirmation', 'source_evidence',
])]
class HistoricalMarketResponse extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'premium' => 'decimal:2',
            'ipt' => 'decimal:2',
            'insurer_fee' => 'decimal:2',
            'broker_fee' => 'decimal:2',
            'compulsory_excess' => 'decimal:2',
            'voluntary_excess' => 'decimal:2',
            'quoted_on' => 'date',
            'valid_until' => 'date',
            'include_in_intelligence' => 'boolean',
            'source_evidence' => 'array',
        ];
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(HistoricalMarketQuote::class, 'historical_market_quote_id');
    }

    public function email(): BelongsTo
    {
        return $this->belongsTo(ImportedEmail::class, 'imported_email_id');
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(UnderwriterOrganisation::class, 'underwriter_organisation_id');
    }
}
