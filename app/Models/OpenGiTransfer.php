<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'quotation_id', 'quote_version_id', 'kind', 'state',
    'broker_reference', 'request_xml', 'response_xml', 'message', 'initiated_by',
])]
class OpenGiTransfer extends Model
{
    use BelongsToBrand, HasUlids;

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(QuoteVersion::class, 'quote_version_id');
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    public function fieldChecks(): HasMany
    {
        return $this->hasMany(OpenGiFieldCheck::class);
    }
}
