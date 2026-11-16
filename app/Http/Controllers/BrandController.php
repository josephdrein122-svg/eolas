<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use Illuminate\View\View;

class BrandController extends Controller
{
    public function index(): View
    {
        abort_unless(auth()->user()->hasPermission('brands.view'), 403);
        $allowed = auth()->user()->accessibleBrands()->pluck('id');

        return view('brands.index', [
            'brands' => Brand::query()->with('legalEntity')->whereIn('id', $allowed)->orderBy('name')->get(),
        ]);
    }

    public function show(Brand $brand): View
    {
        abort_unless(auth()->user()->hasPermission('brands.view') && auth()->user()->canAccessBrand($brand->id), 403);
        $brand->load(['legalEntity', 'branches', 'teams.users', 'settings', 'products']);

        return view('brands.show', ['brand' => $brand]);
    }
}
