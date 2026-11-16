<?php

namespace App\Http\Controllers;

use App\Models\Scheme;
use Illuminate\View\View;

class PricingStudioController extends Controller
{
    public function index(): View
    {
        abort_unless(auth()->user()->hasPermission('pricing.view'), 403);

        return view('pricing.index', [
            'schemes' => Scheme::query()->with(['product', 'insurer'])->orderBy('name')->get(),
        ]);
    }
}
