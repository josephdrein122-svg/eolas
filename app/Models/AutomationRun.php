<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'automation_id', 'brand_id', 'subject_type', 'subject_id', 'trigger_key', 'mode',
    'status', 'trigger_matched', 'condition_results', 'action_results', 'error', 'occurred_at',
])]
class AutomationRun extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'trigger_matched' => 'boolean',
            'condition_results' => 'array',
            'action_results' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }
}
