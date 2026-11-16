<?php

namespace App\Services\Ionad;

use App\Models\IonadExtensionGrant;
use App\Models\IonadExtensionToken;
use App\Models\User;
use App\Services\ActivityRecorder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Staff approval for Ionad Car Autofill. The approval code is exchanged once
 * for a two-hour read token. The quotation reference is never that credential.
 */
class IonadConnection
{
    public function __construct(private ActivityRecorder $activity) {}

    public function enabled(): bool
    {
        return (bool) config('integrations.providers.ionad.enabled');
    }

    /**
     * @return array{enabled: bool, status: string, connection: string, expires_at: ?string}
     */
    public function status(?User $user, mixed $brandId): array
    {
        if (! $this->enabled()) {
            return [
                'enabled' => false,
                'status' => 'Unavailable',
                'connection' => 'Unavailable',
                'expires_at' => null,
            ];
        }

        $token = $user instanceof User && is_string($brandId) && $brandId !== ''
            ? $this->usableToken($user, $brandId)
            : null;

        return [
            'enabled' => true,
            'status' => 'API ready',
            'connection' => $token instanceof IonadExtensionToken ? 'Connected' : 'Not connected',
            'expires_at' => $token?->expires_at?->timezone((string) config('app.timezone'))->format('H:i'),
        ];
    }

    public function approve(User $user, string $brandId): ?string
    {
        if (! $this->enabled() || ! $user->canAccessBrand($brandId) || ! $user->hasPermission('quotes.view', $brandId)) {
            return null;
        }

        $plain = Str::random(48);
        IonadExtensionGrant::query()
            ->where('user_id', $user->id)
            ->where('brand_id', $brandId)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);
        IonadExtensionGrant::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brandId,
            'code_hash' => hash('sha256', $plain),
            'expires_at' => now()->addMinutes(2),
        ]);

        return $plain;
    }

    /**
     * @return array{token: string, expiresAt: string, broker: string}|null
     */
    public function exchange(User $actor, string $code): ?array
    {
        if (! $this->enabled() || $actor->status !== 'active' || ! preg_match('/^[A-Za-z0-9]{32,80}$/', $code)) {
            return null;
        }

        return DB::transaction(function () use ($actor, $code): ?array {
            $grant = IonadExtensionGrant::query()
                ->where('code_hash', hash('sha256', $code))
                ->lockForUpdate()
                ->first();
            $user = $grant?->user;

            if (! $grant instanceof IonadExtensionGrant || $grant->user_id !== $actor->id || ! $grant->usable() || ! $user instanceof User || $user->status !== 'active' || ! $user->canAccessBrand($grant->brand_id) || ! $user->hasPermission('quotes.view', $grant->brand_id)) {
                return null;
            }

            $this->revoke($user, $grant->brand_id);
            $plain = Str::random(48);
            $expires = now()->addHours(2);
            $token = IonadExtensionToken::query()->create([
                'user_id' => $user->id,
                'brand_id' => $grant->brand_id,
                'token_hash' => hash('sha256', $plain),
                'expires_at' => $expires,
            ]);
            $grant->forceFill(['consumed_at' => now()])->save();
            Auth::setUser($user);
            Context::add('brand_id', $grant->brand_id);
            $this->activity->record($token, 'ionad.extension_connected', 'An authorised staff member connected Ionad Autofill for this broker.', null, [
                'expires_at' => $expires->toIso8601String(),
            ]);

            return [
                'token' => $plain,
                'expiresAt' => $expires->toIso8601String(),
                'broker' => (string) $grant->brand?->name,
            ];
        });
    }

    public function revoke(User $user, ?string $brandId = null): void
    {
        $tokens = IonadExtensionToken::query()->where('user_id', $user->id)->whereNull('revoked_at');
        $grants = IonadExtensionGrant::query()->where('user_id', $user->id)->whereNull('consumed_at');

        if (is_string($brandId) && $brandId !== '') {
            $tokens->where('brand_id', $brandId);
            $grants->where('brand_id', $brandId);
        }

        $tokens->update(['revoked_at' => now()]);
        $grants->update(['consumed_at' => now()]);
    }

    private function usableToken(User $user, string $brandId): ?IonadExtensionToken
    {
        return IonadExtensionToken::query()
            ->where('user_id', $user->id)
            ->where('brand_id', $brandId)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->latest('expires_at')
            ->first();
    }
}
