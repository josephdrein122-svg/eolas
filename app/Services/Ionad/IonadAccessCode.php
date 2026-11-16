<?php

namespace App\Services\Ionad;

use App\Models\IonadAccessCode as IonadAccessCodeRecord;
use App\Models\Quotation;
use App\Models\User;
use App\Services\ActivityRecorder;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A one-time code for one Private Car quotation. It is created when an
 * authorised agent asks for it, and it is not the quotation reference.
 */
class IonadAccessCode
{
    public function __construct(
        private ActivityRecorder $activity,
        private IonadConnection $connection,
        private IonadCarQuote $quotes,
    ) {}

    /**
     * @return array{available: bool, availability: string, state: string, waiting: bool}
     */
    public function status(?Quotation $quotation): array
    {
        $quotation?->loadMissing('product');

        if (! $quotation instanceof Quotation || $quotation->product?->code !== 'private_car' || ! $this->connection->enabled()) {
            return [
                'available' => false,
                'availability' => 'Unavailable',
                'state' => 'Unavailable',
                'waiting' => false,
            ];
        }

        $waiting = $this->waiting($quotation);

        return [
            'available' => true,
            'availability' => 'Available',
            'state' => $waiting instanceof IonadAccessCodeRecord
                ? 'Waiting until '.$waiting->expires_at?->timezone((string) config('app.timezone'))->format('H:i')
                : 'No code is waiting',
            'waiting' => $waiting instanceof IonadAccessCodeRecord,
        ];
    }

    public function issue(User $user, Quotation $quotation): ?string
    {
        $quotation->loadMissing('product');

        if (! $this->canIssue($user, $quotation)) {
            return null;
        }

        $plain = Str::random(40);
        $minutes = max(1, (int) config('integrations.providers.ionad.code_ttl_minutes', 10));
        $expires = now()->addMinutes($minutes);

        DB::transaction(function () use ($user, $quotation, $plain, $expires): void {
            IonadAccessCodeRecord::query()
                ->where('quotation_id', $quotation->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);
            IonadAccessCodeRecord::query()->create([
                'quotation_id' => $quotation->id,
                'brand_id' => $quotation->brand_id,
                'user_id' => $user->id,
                'code_hash' => hash('sha256', $plain),
                'expires_at' => $expires,
            ]);
        });

        $this->activity->record($quotation, 'ionad.code_issued', 'An authorised staff member created an Ionad code for this quotation.', $quotation->customer_id, [
            'expires_at' => $expires->toIso8601String(),
        ]);

        return $plain;
    }

    public function revoke(Quotation $quotation): void
    {
        IonadAccessCodeRecord::query()
            ->where('quotation_id', $quotation->id)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);
        $this->activity->record($quotation, 'ionad.code_revoked', 'An authorised staff member revoked the waiting Ionad code.', $quotation->customer_id);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function redeem(string $code): ?array
    {
        if (! $this->connection->enabled() || ! preg_match('/^[A-Za-z0-9]{30,80}$/', $code)) {
            return null;
        }

        return DB::transaction(function () use ($code): ?array {
            $record = IonadAccessCodeRecord::query()
                ->where('code_hash', hash('sha256', $code))
                ->lockForUpdate()
                ->first();

            if (! $record instanceof IonadAccessCodeRecord) {
                return null;
            }

            Context::add('brand_id', $record->brand_id);
            $quotation = $record->quotation;
            $user = $record->user;
            $quotation?->loadMissing('product');

            if (! $record->usable() || ! $quotation instanceof Quotation || ! $user instanceof User || $user->status !== 'active' || ! $user->canAccessBrand($record->brand_id) || ! $user->hasPermission('quotes.view', $record->brand_id) || $quotation->brand_id !== $record->brand_id || $quotation->product?->code !== 'private_car') {
                if ($quotation instanceof Quotation) {
                    $this->activity->record($quotation, 'ionad.code_rejected', 'An Ionad code was rejected.', $quotation->customer_id, [
                        'reason' => $record->usable() ? 'not_authorised' : 'expired_or_used',
                    ]);
                }

                return null;
            }

            $record->forceFill(['consumed_at' => now()])->save();
            Context::add('brand_id', $record->brand_id);

            return $this->quotes->find($record->brand_id, $quotation->reference);
        });
    }

    private function canIssue(User $user, Quotation $quotation): bool
    {
        return $this->connection->enabled()
            && $quotation->product?->code === 'private_car'
            && $user->status === 'active'
            && $user->canAccessBrand($quotation->brand_id)
            && $user->hasPermission('quotes.view', $quotation->brand_id);
    }

    private function waiting(Quotation $quotation): ?IonadAccessCodeRecord
    {
        return IonadAccessCodeRecord::query()
            ->where('quotation_id', $quotation->id)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->latest('expires_at')
            ->first();
    }
}
