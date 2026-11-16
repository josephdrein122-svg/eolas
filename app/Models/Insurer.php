<?php

namespace App\Models;

use App\Enums\RecordStatus;
use Database\Factories\InsurerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'code', 'status'])]
class Insurer extends Model
{
    /** @use HasFactory<InsurerFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'status' => RecordStatus::class,
        ];
    }

    public function schemes(): HasMany
    {
        return $this->hasMany(Scheme::class);
    }
}
