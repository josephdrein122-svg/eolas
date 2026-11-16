<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'hosted_quote_list_id', 'abi_code', 'abi_description', 'vt', 'vt_code',
    'vt_description', 'status', 'first_seen_at', 'last_seen_at', 'raw',
])]
class HostedQuoteValue extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'raw' => 'array',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function list(): BelongsTo
    {
        return $this->belongsTo(HostedQuoteList::class, 'hosted_quote_list_id');
    }
}
