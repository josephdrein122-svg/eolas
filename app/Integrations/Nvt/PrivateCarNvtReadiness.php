<?php

namespace App\Integrations\Nvt;

use App\Models\Brand;

/**
 * Reports whether Private Car NVT can be called. It does not build or send a request.
 * Taxi credentials and product TX are not reused as a Private Car product.
 */
class PrivateCarNvtReadiness
{
    public function __construct(private PrivateCarNvtMapper $mapper) {}

    /**
     * @return array{ready: bool, product_code: ?string, credentials: string, reason: string}
     */
    public function forBrand(Brand $brand): array
    {
        $gaps = $this->mapper->configurationGaps();
        $product = config('integrations.providers.nvt.private_car.product_code');
        $brandConfig = config('integrations.providers.nvt.private_car.brands.'.$brand->code);
        $separate = is_array($brandConfig)
            && is_string($brandConfig['username'] ?? null) && $brandConfig['username'] !== ''
            && is_string($brandConfig['password'] ?? null) && $brandConfig['password'] !== '';
        $shared = trim((string) config('integrations.providers.nvt.username', '')) !== ''
            && (string) config('integrations.providers.nvt.password', '') !== '';

        return [
            'ready' => $gaps === [] && ($shared || $separate),
            'product_code' => is_string($product) && $product !== '' ? $product : null,
            'credentials' => $shared || $separate ? 'configured' : 'not_configured',
            'reason' => $gaps === []
                ? 'Private Car NVT configuration is present. Taxi product TX is not used.'
                : $gaps[0],
        ];
    }

    /**
     * @return list<string>
     */
    public function gaps(Brand $brand): array
    {
        return [
            ...$this->mapper->configurationGaps(),
            $this->forBrand($brand)['credentials'] === 'not_configured'
                ? 'NVT basic authentication is not configured. No request is sent.'
                : 'NVT authentication is configured for the shared account. The secret is not shown.',
        ];
    }
}
