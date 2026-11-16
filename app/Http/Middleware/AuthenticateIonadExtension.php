<?php

namespace App\Http\Middleware;

use App\Models\IonadExtensionToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateIonadExtension
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('integrations.providers.ionad.enabled')) {
            return self::withCors($request, response()->json([
                'success' => false,
                'message' => 'Ionad Autofill is unavailable.',
            ], 503));
        }

        if ($request->isMethod('OPTIONS')) {
            return self::withCors($request, response()->noContent());
        }

        $plain = $request->bearerToken();
        $token = is_string($plain) && $plain !== ''
            ? IonadExtensionToken::query()->where('token_hash', hash('sha256', $plain))->first()
            : null;
        $user = $token?->user;

        if (! $token instanceof IonadExtensionToken || ! $token->usable() || $user === null || $user->status !== 'active' || ! $user->canAccessBrand($token->brand_id) || ! $user->hasPermission('quotes.view', $token->brand_id)) {
            return self::withCors($request, response()->json([
                'success' => false,
                'message' => 'Access denied.',
            ], 401));
        }

        Auth::setUser($user);
        Context::add('brand_id', $token->brand_id);
        $request->attributes->set('ionad_brand_id', $token->brand_id);
        $request->attributes->set('ionad_token_id', $token->id);
        $token->forceFill(['last_used_at' => now()])->save();

        return self::withCors($request, $next($request));
    }

    public static function withCors(Request $request, Response $response): Response
    {
        $origin = (string) $request->headers->get('Origin');
        $allowed = str_starts_with($origin, 'chrome-extension://')
            || str_starts_with($origin, 'http://127.0.0.1')
            || str_starts_with($origin, 'http://localhost');

        if ($origin !== '' && $allowed) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
            $response->headers->set('Vary', 'Origin');
            $response->headers->set('Access-Control-Allow-Headers', 'Authorization, Accept, Content-Type');
            $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, DELETE, OPTIONS');
            $response->headers->set('Access-Control-Allow-Credentials', 'true');
        }

        return $response;
    }
}
