<?php

namespace App\Services\Quotes;

use App\Models\Brand;

/**
 * Says whether a product may be rated. It reads the broker configuration and does not call an insurer.
 */
class RatingAvailability
{
    public function __construct(private RatingConfiguration $configuration) {}

    /**
     * @return array{provider: string, state: string, detail: string}
     */
    public function forProduct(Brand $brand, string $productCode): array
    {
        $resolved = $this->configuration->forProduct($brand, $productCode);

        return [
            'provider' => $resolved['provider'],
            'state' => $resolved['state'],
            'detail' => $resolved['detail'],
        ];
    }
}
