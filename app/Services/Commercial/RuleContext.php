<?php

namespace App\Services\Commercial;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

readonly class RuleContext
{
    public function __construct(
        public string $brandId,
        public ?string $productId = null,
        public ?string $insurerId = null,
        public ?string $schemeId = null,
        public ?string $channel = null,
        public ?string $transactionType = null,
        public ?string $riskCategory = null,
        public ?string $postcode = null,
        public ?int $vehicleAge = null,
        public ?float $vehicleValue = null,
        public ?float $referralAmount = null,
        public string $sampleAmount = '0.00',
        public ?CarbonInterface $on = null,
    ) {}

    public function date(): string
    {
        return ($this->on ?? Carbon::now())->toDateString();
    }
}
