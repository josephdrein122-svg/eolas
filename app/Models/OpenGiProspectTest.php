<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'submission_token', 'state', 'customer_name', 'result', 'broker_reference',
    'policy_reference', 'message', 'request_xml', 'response_xml', 'errors', 'initiated_by',
])]
class OpenGiProspectTest extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'errors' => 'array',
        ];
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }
}
