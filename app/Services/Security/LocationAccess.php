<?php

namespace App\Services\Security;

use App\Models\ApprovedLoginLocation;
use App\Models\User;

class LocationAccess
{
    public function __construct(private ClientAddress $addresses) {}

    public function allows(User $user, string $ip): bool
    {
        if (! $user->requires_approved_location) {
            return true;
        }

        $ip = $this->addresses->normalise($ip);

        if ($ip === '') {
            return false;
        }

        $candidates = [$ip];

        if ($this->addresses->isLoopback($ip)) {
            $public = $this->addresses->outboundPublic();

            if ($public !== '') {
                $candidates[] = $public;
            }
        }

        return ApprovedLoginLocation::query()
            ->where('status', 'active')
            ->whereIn('public_ip', $candidates)
            ->exists();
    }
}
