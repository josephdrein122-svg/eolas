<?php

namespace App\Models;

use App\Enums\AutomationStatus;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand_id', 'created_by', 'name', 'description', 'status', 'trigger_key',
    'trigger_config', 'conditions', 'actions', 'delay_minutes', 'starter',
    'last_run_at', 'next_check_at',
])]
class Automation extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => AutomationStatus::class,
            'trigger_config' => 'array',
            'conditions' => 'array',
            'actions' => 'array',
            'delay_minutes' => 'integer',
            'starter' => 'boolean',
            'last_run_at' => 'datetime',
            'next_check_at' => 'datetime',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }
}
