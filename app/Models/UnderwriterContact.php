<?php

namespace App\Models;

use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'underwriter_organisation_id', 'name', 'email', 'telephone',
    'information_source', 'information_confirmed_on', 'status',
])]
class UnderwriterContact extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'information_confirmed_on' => 'date',
            'status' => RecordStatus::class,
        ];
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(UnderwriterOrganisation::class, 'underwriter_organisation_id');
    }
}
