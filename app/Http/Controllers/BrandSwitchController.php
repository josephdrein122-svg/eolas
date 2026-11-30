<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class BrandSwitchController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'brand_id' => ['required', 'ulid'],
        ]);

        abort_unless($request->user()->canAccessBrand($data['brand_id']), 403);

        $request->session()->put('brand_id', $data['brand_id']);
        $request->user()->forceFill(['current_brand_id' => $data['brand_id']])->save();

        return redirect()->route('dashboard')->with('status', 'Brand changed.');
    }
}
