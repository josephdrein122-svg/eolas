<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Ionad\IonadConnection;
use App\Services\Security\ClientAddress;
use App\Services\Security\LocationAccess;
use App\Services\Security\SecurityMonitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(LoginRequest $request, ClientAddress $addresses, LocationAccess $locations, SecurityMonitor $monitor): RedirectResponse
    {
        $credentials = $request->safe()->only(['email', 'password']);
        $ip = $addresses->from($request);
        $blocked = $monitor->blocked($ip);

        if ($blocked !== null) {
            $monitor->record($request, 'LOGIN_BLOCKED', 'BLOCKED', null, $credentials['email'], 'HIGH', $blocked->reason);

            throw ValidationException::withMessages([
                'email' => 'This network is temporarily blocked after repeated failed sign-in attempts.',
            ]);
        }

        $user = User::query()->where('email', $credentials['email'])->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            $monitor->record($request, 'LOGIN_FAILED', 'DENIED', $user, $credentials['email'], 'LOW', 'The email or password did not match.');

            throw ValidationException::withMessages([
                'email' => 'These credentials do not match our records.',
            ]);
        }

        if (! $locations->allows($user, $ip)) {
            $monitor->record($request, 'LOCATION_BLOCKED', 'BLOCKED', $user, $user->email, 'MEDIUM', 'Sign-in was outside an approved location.');

            throw ValidationException::withMessages([
                'email' => 'Access is restricted to an approved company network. An administrator can allow this account from any location.',
            ]);
        }

        if ($user->status !== 'active') {
            throw ValidationException::withMessages([
                'email' => 'This account is suspended.',
            ]);
        }

        if (str_ends_with(strtolower($user->email), '@eolas.test') && ! app()->environment('local', 'testing')) {
            throw ValidationException::withMessages([
                'email' => 'These credentials do not match our records.',
            ]);
        }

        if ($user->hasMfaEnabled()) {
            $request->session()->put('mfa.user_id', $user->id);
            $request->session()->put('mfa.remember', $request->boolean('remember'));

            return redirect()->route('mfa.challenge');
        }

        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();
        $monitor->record($request, 'LOGIN_SUCCESS', 'ALLOWED', $user, $user->email);

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request, IonadConnection $connection): RedirectResponse
    {
        $user = $request->user();

        if ($user !== null) {
            $connection->revoke($user);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
