<?php

namespace App\Services\Rating;

use App\Integrations\Nvt\PrivateCarNvtReadiness;
use App\Models\Quotation;
use App\Services\Motor\MotorRiskCatalogue;

/**
 * Private Car has no authorised insurer API. This channel records that fact
 * and does not call NVT, Open GI, or a comparison website. Taxi product TX
 * is intentionally not used.
 */
class PrivateCarQuoteChannel
{
    public function __construct(
        private MotorRiskCatalogue $catalogue,
        private PrivateCarNvtReadiness $readiness,
    ) {}

    /**
     * @return array{called: bool, provider: null, nvt_product: null, state: string, reason: string}
     */
    public function enquire(Quotation $quotation): array
    {
        abort_unless($quotation->product?->code === 'private_car', 404);
        abort_if($this->catalogue->nvtProduct('private_car') !== null, 500);

        $result = [
            'called' => false,
            'provider' => null,
            'nvt_product' => null,
            'state' => 'not_requested',
            'reason' => 'This price enquiry does not send a rating request. All Sport Private Car Get Quote uses the configured provider, and Taxi product TX is not used.',
        ];

        $version = $quotation->latestVersion;
        abort_if($version === null, 404);

        $quotation->loadMissing('brand');
        $readiness = $quotation->brand !== null
            ? $this->readiness->forBrand($quotation->brand)
            : ['ready' => false, 'product_code' => null, 'credentials' => 'not_configured'];
        $proposal = $version->proposal_data ?? [];
        $proposal['private_car_price_enquiry'] = [
            ...$result,
            'recorded_at' => now()->toIso8601String(),
            'nvt_ready' => $readiness['ready'],
            'nvt_product_code' => $readiness['product_code'],
            'nvt_credentials' => $readiness['credentials'],
        ];
        $version->proposal_data = $proposal;
        $version->save();

        return $result;
    }
}
