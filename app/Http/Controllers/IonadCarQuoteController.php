<?php

namespace App\Http\Controllers;

use App\Services\Ionad\IonadCarQuote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IonadCarQuoteController extends Controller
{
    public function show(Request $request, string $quoteReference, IonadCarQuote $quotes): JsonResponse
    {
        $payload = $quotes->find((string) $request->attributes->get('ionad_brand_id'), $quoteReference);

        if ($payload === null) {
            return response()->json([
                'success' => false,
                'message' => 'No quote found for that reference.',
            ], 404);
        }

        return response()->json($payload);
    }
}
