<?php

namespace App\Integrations\Brooms;

use App\Models\Brand;

/**
 * The Open Interchange trading-brand code. It is not the Eòlas display name
 * and it is not written into a Hosted eQuotes Motor document.
 */
class OpenInterchangeBrandCode
{
    public function forBrand(?Brand $brand): string
    {
        if (! $brand instanceof Brand) {
            return '';
        }

        $value = config('integrations.providers.brooms.brand_codes.'.$brand->code);

        if (! is_string($value)) {
            return '';
        }

        return trim($value);
    }
}
