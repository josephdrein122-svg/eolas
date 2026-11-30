<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\MfaChallengeRequest;
use App\Http\Requests\Auth\MfaConfirmRequest;
use App\Models\User;
use App\Services\Security\ClientAddress;
use App\Services\Security\LocationAccess;
use App\Services\Security\SecurityMonitor;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use PragmaRX\Google2FA\Google2FA;

class MfaController extends Controller
{
    public function create(Request $request): View|RedirectResponse
    {
        if (! $request->session()->has('mfa.user_id')) {
            return redirect()->route('login');
        }

        return view('auth.mfa-challenge');
    }

    public function store(MfaChallengeRequest $request, ClientAddress $addresses, LocationAccess $locations, SecurityMonitor $monitor): RedirectResponse
    {
        $user = User::query()->findOrFail($request->session()->get('mfa.user_id'));

        if (! $this->passes($user, $request->string('code')->toString())) {
            $monitor->record($request, 'LOGIN_FAILED', 'DENIED', $user, $user->email, 'LOW', 'The authentication code was not valid.');

            throw ValidationException::withMessages([
                'code' => 'That authentication code is not valid.',
            ]);
        }

        if (! $locations->allows($user, $addresses->from($request))) {
            $monitor->record($request, 'LOCATION_BLOCKED', 'BLOCKED', $user, $user->email, 'MEDIUM', 'Sign-in was outside an approved location.');
            $request->session()->forget('mfa.user_id');

            throw ValidationException::withMessages([
                'code' => 'Access is restricted to an approved company network.',
            ]);
        }

        Auth::login($user, (bool) $request->session()->pull('mfa.remember'));
        $request->session()->forget('mfa.user_id');
        $request->session()->regenerate();
        $request->session()->put('mfa.passed', true);
        $user->forceFill(['last_login_at' => now()])->save();
        $monitor->record($request, 'LOGIN_SUCCESS', 'ALLOWED', $user, $user->email);

        return redirect()->intended(route('dashboard'));
    }

    public function edit(Request $request): View
    {
        $user = $request->user();
        $google2fa = new Google2FA;
        $secret = $user->mfa_secret;

        if (! $user->hasMfaEnabled()) {
            $secret = $google2fa->generateSecretKey();
            $user->forceFill([
                'mfa_secret' => $secret,
                'mfa_confirmed_at' => null,
            ])->save();
        }

        $qr = null;
        if (! $user->hasMfaEnabled()) {
            $url = $google2fa->getQRCodeUrl(config('eolas.name'), $user->email, $secret);
            $qr = (new Writer(new ImageRenderer(new RendererStyle(180), new SvgImageBackEnd)))->writeString($url);
        }

        return view('auth.mfa-setup', [
            'secret' => $user->hasMfaEnabled() ? null : $secret,
            'qr' => $qr,
            'enabled' => $user->hasMfaEnabled(),
        ]);
    }

    public function confirm(MfaConfirmRequest $request): RedirectResponse
    {
        $user = $request->user();
        $google2fa = new Google2FA;

        if (! $google2fa->verifyKey((string) $user->mfa_secret, $request->string('code')->toString(), 1)) {
            throw ValidationException::withMessages([
                'code' => 'That authentication code is not valid.',
            ]);
        }

        $plain = collect(range(1, 8))->map(fn (): string => Str::upper(Str::random(5)).'-'.Str::upper(Str::random(5)))->all();

        $user->forceFill([
            'mfa_confirmed_at' => now(),
            'mfa_recovery_codes' => array_map(fn (string $code): string => hash('sha256', str_replace('-', '', $code)), $plain),
        ])->save();

        $request->session()->put('mfa.passed', true);

        return redirect()->route('mfa.setup')->with('recovery_codes', $plain)->with('status', 'Multi-factor authentication is now enabled.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
        ]);

        $request->user()->forceFill([
            'mfa_secret' => null,
            'mfa_recovery_codes' => null,
            'mfa_confirmed_at' => null,
        ])->save();

        return redirect()->route('mfa.setup')->with('status', 'Multi-factor authentication has been turned off.');
    }

    private function passes(User $user, string $code): bool
    {
        $normalised = strtoupper(str_replace(['-', ' '], '', $code));
        $google2fa = new Google2FA;

        if (preg_match('/^\d{6}$/', $normalised) === 1 && $google2fa->verifyKey((string) $user->mfa_secret, $normalised, 1)) {
            return true;
        }

        $hashes = $user->mfa_recovery_codes ?? [];
        $hash = hash('sha256', $normalised);

        if (! in_array($hash, $hashes, true)) {
            return false;
        }

        $user->forceFill([
            'mfa_recovery_codes' => array_values(array_filter($hashes, fn (string $stored): bool => ! hash_equals($stored, $hash))),
        ])->save();

        return true;
    }
}
