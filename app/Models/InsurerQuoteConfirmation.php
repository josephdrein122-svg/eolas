<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'quotation_id', 'insurer_matrix_entry_id', 'insurer_quote_option_id',
    'insurer_name', 'insurer_reference', 'insurer_premium', 'ipt', 'insurer_fees', 'customer_premium',
    'cover_start_date', 'excess', 'terms', 'document_id', 'confirmed_by', 'confirmed_at',
])]
class InsurerQuoteConfirmation extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'insurer_premium' => 'decimal:2',
            'ipt' => 'decimal:2',
            'insurer_fees' => 'decimal:2',
            'customer_premium' => 'decimal:2',
            'excess' => 'decimal:2',
            'cover_start_date' => 'date',
            'confirmed_at' => 'datetime',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(InsurerMatrixEntry::class, 'insurer_matrix_entry_id');
    }

    public function option(): BelongsTo
    {
        return $this->belongsTo(InsurerQuoteOption::class, 'insurer_quote_option_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    public static function recordedFor(ESignPack $pack, array $facts): bool
    {
        $id = $facts['confirmation_id'] ?? null;

        if (($facts['confirmed'] ?? false) !== true || ! is_string($id) || $id === '') {
            return false;
        }

        $confirmation = static::query()->withoutGlobalScopes()->find($id);

        return $confirmation instanceof self
            && $confirmation->quotation_id === $pack->quotation_id
            && $confirmation->brand_id === $pack->brand_id
            && $confirmation->confirmed_at !== null;
    }
}
