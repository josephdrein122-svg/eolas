<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'quotation_id', 'quote_version_id', 'brand_id', 'requested_by', 'attempt_number', 'status', 'http_status', 'result',
    'environment', 'endpoint', 'product', 'select_list', 'request_xml', 'risk_xml', 'response_xml', 'soap_request', 'soap_response',
])]
class MotorQuoteAttempt extends Model
{
    use HasUlids;

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function quoteVersion(): BelongsTo
    {
        return $this->belongsTo(QuoteVersion::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
