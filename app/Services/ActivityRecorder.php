<?php

namespace App\Services;

use App\Events\ActivityOccurred;
use App\Support\Redactor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;

class ActivityRecorder
{
    /**
     * @param  array<string, mixed>  $properties
     */
    public function record(Model $subject, string $event, string $description, ?string $customerId = null, array $properties = []): void
    {
        $brandId = $subject->getAttribute('brand_id') ?: Context::get('brand_id');

        event(new ActivityOccurred(
            brandId: (string) $brandId,
            customerId: $customerId,
            event: $event,
            description: $description,
            subjectType: $subject::class,
            subjectId: (string) $subject->getKey(),
            properties: Redactor::scrub($properties),
            causerId: auth()->id() ? (string) auth()->id() : null,
        ));
    }
}
