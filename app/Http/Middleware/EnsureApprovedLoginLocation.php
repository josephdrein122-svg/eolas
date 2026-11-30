<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Security\ClientAddress;
use App\Services\Security\LocationAccess;
use App\Services\Security\SecurityMonitor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureApprovedLoginLocation
{
    public function __construct(
        private ClientAddress $addresses,
        private LocationAccess $access,
        private SecurityMonitor $monitor,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $this->access->allows($user, $this->addresses->from($request))) {
            return $next($request);
        }

        $this->monitor->record($request, 'LOCATION_BLOCKED', 'BLOCKED', $user, $user->email, 'MEDIUM', 'Signed-in session was outside an approved location.');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $message = 'Access is restricted to an approved company network.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
