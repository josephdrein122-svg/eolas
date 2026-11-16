<?php

namespace App\Http\Controllers;

use App\Integrations\GetAddress\GetAddressClient;
use App\Integrations\IdealPostcodes\IdealPostcodesClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AddressLookupController extends Controller
{
    public function suggestions(Request $request, GetAddressClient $getAddress, IdealPostcodesClient $ideal): JsonResponse
    {
        $data = $request->validate([
            'postcode' => ['required', 'string', 'max:12'],
        ]);

        return response()->json($this->provider($getAddress, $ideal)->suggestions($data['postcode']));
    }

    public function retrieve(Request $request, GetAddressClient $getAddress, IdealPostcodesClient $ideal): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'max:200'],
        ]);

        return response()->json($this->provider($getAddress, $ideal)->retrieve($data['id']));
    }

    private function provider(GetAddressClient $getAddress, IdealPostcodesClient $ideal): GetAddressClient|IdealPostcodesClient
    {
        if ((bool) config('integrations.providers.ideal_postcodes.enabled', false)) {
            return $ideal;
        }

        return $getAddress;
    }
}
