<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function index(): View|RedirectResponse
    {
        abort_unless(auth()->user()->hasPermission('products.view'), 403);

        if (ProductControlController::canOpen(auth()->user())) {
            return redirect()->route('product-control.index');
        }

        return view('products.index', [
            'products' => Product::query()
                ->with(['versions', 'schemes.insurer'])
                ->whereHas('brands', fn ($query) => $query->where('brands.id', Context::get('brand_id'))->where('brand_product.is_active', true))
                ->brokerCatalogue()
                ->get(),
        ]);
    }
}
