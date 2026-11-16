<?php

namespace App\Services\Commercial;

use App\Models\Product;
use Illuminate\Support\Facades\Context;

class BrandProduct
{
    public function find(string $productId): Product
    {
        $brandId = Context::get('brand_id');
        $product = Product::query()
            ->whereKey($productId)
            ->whereHas('brands', fn ($query) => $query->where('brands.id', $brandId)->where('brand_product.is_active', true))
            ->first();

        abort_unless($product instanceof Product, 404);

        return $product;
    }
}
