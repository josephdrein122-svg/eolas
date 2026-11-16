<?php

namespace App\Models\Concerns;

use App\Models\ExternalReference;
use Illuminate\Database\Eloquent\Relations\MorphMany;

trait HasExternalReferences
{
    public function externalReferences(): MorphMany
    {
        return $this->morphMany(ExternalReference::class, 'referenceable');
    }
}
