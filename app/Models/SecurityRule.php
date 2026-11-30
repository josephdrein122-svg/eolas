<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'rule_key', 'enabled', 'severity', 'window_seconds', 'threshold_count',
    'threshold_secondary', 'automated_action', 'title', 'description',
])]
class SecurityRule extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
        ];
    }
}
