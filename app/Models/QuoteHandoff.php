<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'quotation_id', 'quote_version_id', 'insurer_quote_selection_id',
    'kind', 'mode', 'status', 'quote_reference', 'insurer_sequence', 'snapshot',
    'initiated_by', 'occurred_at', 'superseded_at',
])]
class QuoteHandoff extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'occurred_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function selection(): BelongsTo
    {
        return $this->belongsTo(InsurerQuoteSelection::class, 'insurer_quote_selection_id');
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    public function label(): string
    {
        if ($this->kind === 'no_insurer') {
            return 'Broker handoff simulated — no insurer selected';
        }

        return 'Simulated transfer';
    }
}
