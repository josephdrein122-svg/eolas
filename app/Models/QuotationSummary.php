<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'quotation_id', 'underwriter_response_id', 'explanation', 'prepared_by'])]
class QuotationSummary extends Model
{
    use BelongsToBrand, HasUlids;

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function response(): BelongsTo
    {
        return $this->belongsTo(UnderwriterResponse::class, 'underwriter_response_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }
}
