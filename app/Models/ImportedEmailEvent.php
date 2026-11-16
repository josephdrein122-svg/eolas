<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'imported_email_id', 'event', 'description', 'actor_id'])]
class ImportedEmailEvent extends Model
{
    use BelongsToBrand, HasUlids;

    public function email(): BelongsTo
    {
        return $this->belongsTo(ImportedEmail::class, 'imported_email_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
