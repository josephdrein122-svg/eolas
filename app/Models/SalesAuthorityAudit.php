<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'sales_authority_id', 'user_id', 'action', 'before', 'after'])]
class SalesAuthorityAudit extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
        ];
    }

    public function authority(): BelongsTo
    {
        return $this->belongsTo(SalesAuthority::class, 'sales_authority_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
