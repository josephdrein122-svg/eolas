<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Motor\PrivateCarVehicleLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

/**
 * Private Car registration lookup. NVT supplies the vehicle details.
 * Open GI identification runs only when Open GI is the selected vehicle provider.
 */
class PrivateCarVehicleController extends Controller
{
    public function registration(Request $request, PrivateCarVehicleLookup $lookup): JsonResponse
    {
        $data = $request->validate([
            'registration' => ['required', 'string', 'max:20'],
        ]);

        return response()->json($lookup->registration($data['registration']));
    }

    public function publicRegistration(Request $request, string $journey, PrivateCarVehicleLookup $lookup): JsonResponse
    {
        $code = match ($journey) {
            'all-sport' => 'HBR',
            'got-2-insure' => 'G2I',
            'riviera' => 'RIV',
            default => abort(404),
        };
        $brand = Brand::query()->where('code', $code)->where('status', 'active')->first();

        if (! $brand instanceof Brand || ! $brand->products()->where('products.code', 'private_car')->wherePivot('is_active', true)->exists()) {
            abort(404);
        }

        Context::add('brand_id', $brand->id);
        $data = $request->validate([
            'registration' => ['required', 'string', 'max:20'],
        ]);

        return response()->json($lookup->registration($data['registration'], $brand));
    }

    public function search(Request $request, Quotation $quotation, PrivateCarVehicleLookup $lookup): JsonResponse
    {
        $this->authorize('view', $quotation);
        $user = auth()->user();
        abort_unless($user instanceof User && $user->hasPermission('quotes.create'), 403);
        $data = $request->validate([
            'registration' => ['required', 'string', 'max:20'],
        ]);
        $result = $lookup->search($quotation, $user, $data['registration']);

        if ($result['saved'] === true) {
            session()->flash('status', $result['message']);
        }

        return response()->json($result);
    }
}
