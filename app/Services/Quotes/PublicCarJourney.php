<?php

namespace App\Services\Quotes;

use App\Models\Brand;

/**
 * Resolves the public Private Car journey from the brand on the quotation
 * or in the agent workspace. The public URL stays the authority after it is issued.
 */
class PublicCarJourney
{
    public function url(?Brand $brand): ?string
    {
        $route = $this->routeName($brand);

        return is_string($route) ? route($route) : null;
    }

    public function routeName(?Brand $brand): ?string
    {
        if (! $brand instanceof Brand || $brand->status !== 'active') {
            return null;
        }

        if (! $brand->products()->where('products.code', 'private_car')->wherePivot('is_active', true)->exists()) {
            return null;
        }

        return match ($brand->code) {
            'HBR' => 'quote.all-sport.private-car',
            'G2I' => 'quote.g2i.private-car',
            'RIV' => 'quote.riviera.private-car',
            default => null,
        };
    }

    public function lookupRoute(?Brand $brand): ?string
    {
        return match ($brand?->code) {
            'HBR' => 'all-sport',
            'G2I' => 'got-2-insure',
            'RIV' => 'riviera',
            default => null,
        };
    }
}
