<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'quotation_id', 'quote_version_id', 'insurer_quote_selection_id',
    'user_id', 'insurer_name', 'selection_selected_at', 'xml', 'submitted', 'mapping_revision',
])]
class OpenGiComprehensivePreview extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'selection_selected_at' => 'datetime',
            'submitted' => 'array',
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

    public function selection(): BelongsTo
    {
        return $this->belongsTo(InsurerQuoteSelection::class, 'insurer_quote_selection_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
