<?php

namespace App\Services\Commercial;

use App\Models\ConfigurationAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;

class ConfigurationAuditRecorder
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(Model $subject, string $action, ?array $before, ?array $after, ?string $reason = null, ?string $productId = null): void
    {
        $brandId = Context::get('brand_id');

        if (! is_string($brandId) || $brandId === '') {
            return;
        }

        ConfigurationAudit::query()->create([
            'brand_id' => $brandId,
            'product_id' => $productId ?? ($subject->getAttribute('product_id') ?: null),
            'user_id' => auth()->id(),
            'subject_type' => $subject::class,
            'subject_id' => (string) $subject->getKey(),
            'action' => $action,
            'reason' => $reason,
            'before' => $before,
            'after' => $after,
        ]);
    }
}
