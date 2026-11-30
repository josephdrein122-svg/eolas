<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['brand_id', 'body', 'sensitive', 'review_status', 'source_key'])]
class InsurerMatrixNote extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'sensitive' => 'boolean',
        ];
    }
}
