<?php

namespace App\Http\Controllers;

use App\Models\InsuredRisk;
use App\Models\Product;
use Illuminate\View\View;

class CommercialInsuranceController extends Controller
{
    public function index(): View
    {
        abort_unless(auth()->user()->hasPermission('commercial.view'), 403);

        return view('commercial.index', [
            'product' => Product::query()->where('code', 'commercial')->first(),
            'risks' => InsuredRisk::query()->with('customer')->latest()->limit(20)->get(),
        ]);
    }
}
