<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AuthenticateIonadExtension;
use App\Models\User;
use App\Services\Ionad\IonadConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;

class IonadExtensionConnectController extends Controller
{
    public function show(IonadConnection $connection): View
    {
        abort_unless($connection->enabled(), 404);

        return view('integrations.ionad-connect', [
            'ionad' => $connection->status(auth()->user(), Context::get('brand_id')),
        ]);
    }

    public function exchange(Request $request, IonadConnection $connection): JsonResponse
    {
        if (! $connection->enabled()) {
            return AuthenticateIonadExtension::withCors($request, response()->json([
                'success' => false,
                'message' => 'Ionad Autofill is unavailable.',
            ], 503));
        }

        $origin = (string) $request->headers->get('Origin');
        $originHost = parse_url($origin, PHP_URL_HOST);
        $user = $request->user();

        if ($origin !== '' && (! is_string($originHost) || strcasecmp($originHost, $request->getHost()) !== 0)) {
            return AuthenticateIonadExtension::withCors($request, response()->json([
                'success' => false,
                'message' => 'No connection is waiting.',
            ], 404));
        }

        if (! $user instanceof User) {
            return AuthenticateIonadExtension::withCors($request, response()->json([
                'success' => false,
                'message' => 'Access denied.',
            ], 401));
        }

        $issued = $connection->exchange($user, (string) $request->input('code'));

        if ($issued === null) {
            return AuthenticateIonadExtension::withCors($request, response()->json([
                'success' => false,
                'message' => 'No connection is waiting.',
            ], 404));
        }

        return AuthenticateIonadExtension::withCors($request, response()->json([
            'success' => true,
            'token' => $issued['token'],
            'expiresAt' => $issued['expiresAt'],
            'broker' => $issued['broker'],
        ]));
    }
}
