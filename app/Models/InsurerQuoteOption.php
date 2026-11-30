<?php

namespace App\Models;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use Database\Factories\InsurerQuoteOptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'quote_version_id', 'insurer_id', 'scheme_id', 'status', 'outcome', 'provider', 'result_source',
    'reason_code', 'reason_text', 'cover_type', 'gross_premium', 'ipt', 'fees', 'broker_fee', 'agent_fee_adjustment',
    'total', 'excess', 'compulsory_excess', 'voluntary_excess', 'currency', 'response_data',
    'conditions', 'endorsements', 'exclusions', 'referral', 'external_reference', 'quoted_at', 'expires_at',
])]
class InsurerQuoteOption extends Model
{
    /** @use HasFactory<InsurerQuoteOptionFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => QuoteStatus::class,
            'outcome' => InsurerOutcome::class,
            'conditions' => 'array',
            'endorsements' => 'array',
            'exclusions' => 'array',
            'referral' => 'array',
            'compulsory_excess' => 'decimal:2',
            'voluntary_excess' => 'decimal:2',
            'broker_fee' => 'decimal:2',
            'agent_fee_adjustment' => 'decimal:2',
            'gross_premium' => 'decimal:2',
            'ipt' => 'decimal:2',
            'fees' => 'decimal:2',
            'total' => 'decimal:2',
            'excess' => 'decimal:2',
            'response_data' => 'array',
            'quoted_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function quoteVersion(): BelongsTo
    {
        return $this->belongsTo(QuoteVersion::class);
    }

    public function insurer(): BelongsTo
    {
        return $this->belongsTo(Insurer::class);
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(Scheme::class);
    }
}
