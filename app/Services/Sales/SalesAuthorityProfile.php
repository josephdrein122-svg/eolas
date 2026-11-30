<?php

namespace App\Services\Sales;

use App\Models\SalesAuthority;

class SalesAuthorityProfile
{
    /**
     * @param  list<string>  $productCodes
     */
    public function __construct(
        public ?SalesAuthority $source,
        public array $productCodes,
        public bool $manualQuotes,
        public bool $amendBrokerFees,
        public string $maxFixedDiscount,
        public string $maxPercentDiscount,
        public string $maxFeeWaiver,
        public string $maxPriceIncrease,
        public bool $requestOverrides,
        public bool $approveReferrals,
        public bool $activatePricingRules,
        public bool $viewCommission,
        public bool $authoriseQuotes,
        public bool $configured,
    ) {}

    public static function unrestricted(): self
    {
        return new self(null, [], false, false, '0.00', '0.00', '0.00', '0.00', false, false, false, false, true, false);
    }

    public function sells(string $productCode): bool
    {
        return $this->productCodes === [] || in_array($productCode, $this->productCodes, true);
    }
}
