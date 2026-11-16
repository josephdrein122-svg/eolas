<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AuthenticateIonadExtension;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Ionad\IonadAccessCode;
use App\Services\Ionad\IonadConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class IonadAccessCodeController extends Controller
{
    public function store(Request $request, Quotation $quotation, IonadAccessCode $codes): JsonResponse
    {
        $this->authorize('view', $quotation);
        $user = $request->user();

        if (! $user instanceof User) {
            abort(403);
        }

        $plain = $codes->issue($user, $quotation);

        if (! is_string($plain)) {
            return response()->json([
                'success' => false,
                'message' => 'Ionad Autofill is unavailable for this quotation.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'code' => $plain,
        ])->header('Cache-Control', 'no-store');
    }

    public function destroy(Quotation $quotation, IonadAccessCode $codes): RedirectResponse
    {
        $this->authorize('view', $quotation);
        $codes->revoke($quotation);

        return back()->with('status', 'The waiting Ionad code was revoked.');
    }

    public function redeem(Request $request, IonadConnection $connection, IonadAccessCode $codes): JsonResponse
    {
        if (! $connection->enabled()) {
            return AuthenticateIonadExtension::withCors($request, response()->json([
                'success' => false,
                'message' => 'Ionad Autofill is unavailable.',
            ], 503));
        }

        $payload = $codes->redeem((string) $request->input('code'));

        if ($payload === null) {
            Log::info('Ionad autofill code was rejected.');

            return AuthenticateIonadExtension::withCors($request, response()->json([
                'success' => false,
                'message' => 'No quote found for that code.',
            ], 404));
        }

        return AuthenticateIonadExtension::withCors($request, response()->json($payload)->header('Cache-Control', 'no-store'));
    }
}
