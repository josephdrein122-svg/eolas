<?php

namespace App\Services\EmailIntelligence;

use App\Models\BrandSetting;
use App\Models\ImportedEmail;
use App\Models\RetentionAction;
use App\Models\User;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class RetentionPolicy
{
    /**
     * @return array<string, mixed>|null
     */
    public function current(): ?array
    {
        $brandId = Context::get('brand_id');

        if (! is_string($brandId) || $brandId === '') {
            return null;
        }

        $setting = BrandSetting::query()->where('brand_id', $brandId)->where('key', 'email_retention')->first();

        return $setting?->value;
    }

    public function allowsFileImport(): bool
    {
        $policy = $this->current();

        return is_array($policy) && isset($policy['acknowledged_at'], $policy['period_days']);
    }

    public function acknowledge(User $actor, int $days, ?string $note): void
    {
        $brandId = Context::get('brand_id');

        if (! is_string($brandId) || $brandId === '') {
            throw ValidationException::withMessages(['brand' => 'Select a broker before recording a retention policy.']);
        }

        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $brandId, 'key' => 'email_retention'],
            ['value' => [
                'period_days' => $days,
                'scope' => 'Files selected by an authorised reviewer. No mailbox is connected.',
                'note' => $note,
                'acknowledged_at' => now()->toIso8601String(),
                'acknowledged_by' => $actor->id,
            ]],
        );

        RetentionAction::query()->create([
            'brand_id' => $brandId,
            'actor_id' => $actor->id,
            'action' => 'policy_recorded',
            'record_count' => 0,
            'note' => 'Retention of '.$days.' days recorded. '.$note,
        ]);
    }

    public function periodDays(): ?int
    {
        $policy = $this->current();

        return is_array($policy) ? (int) ($policy['period_days'] ?? 0) : null;
    }

    public function deleteExpired(User $actor): int
    {
        $brandId = Context::get('brand_id');
        $messages = ImportedEmail::query()
            ->whereNotNull('retain_until')
            ->whereDate('retain_until', '<', now()->toDateString())
            ->get();

        foreach ($messages as $message) {
            $message->delete();
        }

        RetentionAction::query()->create([
            'brand_id' => $brandId,
            'actor_id' => $actor->id,
            'action' => 'expired_deleted',
            'record_count' => $messages->count(),
            'note' => 'Imported messages past their retention date were deleted for this broker. Source files already extracted are removed with the batch directory when the batch is deleted separately.',
        ]);

        return $messages->count();
    }

    public function forgetStoredFile(?string $path): void
    {
        if ($path !== null && $path !== '' && ! str_contains($path, '..')) {
            Storage::disk('local')->deleteDirectory($path);
        }
    }
}
