<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'quotation_id', 'open_gi_transfer_id', 'frame', 'field',
    'submitted_value', 'enumeration', 'api_state', 'verified_at', 'verified_by', 'note',
])]
class OpenGiFieldCheck extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
        ];
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(OpenGiTransfer::class, 'open_gi_transfer_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
