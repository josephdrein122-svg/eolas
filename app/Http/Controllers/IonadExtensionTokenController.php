<?php

namespace App\Http\Controllers;

use App\Models\IonadExtensionToken;
use App\Services\Ionad\IonadConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

class IonadExtensionTokenController extends Controller
{
    public function store(IonadConnection $connection): RedirectResponse
    {
        $user = auth()->user();
        $brandId = Context::get('brand_id');
        abort_unless($connection->enabled() && $user !== null && is_string($brandId) && $brandId !== '', 403);
        $code = $connection->approve($user, $brandId);
        abort_unless(is_string($code), 403);

        return back()->with('ionad_grant', $code)->with('status', 'Ionad Autofill is approved for this broker. Return to the extension. You do not need to copy a token.');
    }

    public function revokeCurrent(Request $request): JsonResponse
    {
        $token = IonadExtensionToken::query()->find($request->attributes->get('ionad_token_id'));

        if ($token instanceof IonadExtensionToken && $token->revoked_at === null) {
            $token->forceFill(['revoked_at' => now()])->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'The Ionad Autofill connection was revoked.',
        ]);
    }

    public function destroy(IonadConnection $connection): RedirectResponse
    {
        $user = auth()->user();
        $brandId = Context::get('brand_id');
        abort_unless($user !== null && is_string($brandId) && $brandId !== '', 403);
        $connection->revoke($user, $brandId);

        return back()->with('status', 'The Ionad autofill connection was revoked.');
    }
}
