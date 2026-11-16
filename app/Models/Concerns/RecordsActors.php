<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait RecordsActors
{
    public static function bootRecordsActors(): void
    {
        static::creating(function (self $model): void {
            $userId = auth()->id();

            if ($userId && in_array('created_by', $model->getFillable(), true) && empty($model->created_by)) {
                $model->created_by = $userId;
            }

            if ($userId && in_array('updated_by', $model->getFillable(), true) && empty($model->updated_by)) {
                $model->updated_by = $userId;
            }
        });

        static::updating(function (self $model): void {
            $userId = auth()->id();

            if ($userId && in_array('updated_by', $model->getFillable(), true)) {
                $model->updated_by = $userId;
            }
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
