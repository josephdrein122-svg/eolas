<?php

namespace App\Services\Rating;

use App\Integrations\Nvt\MockNvtClient;
use App\Integrations\Nvt\NvtClient;
use InvalidArgumentException;

class RatingManager
{
    public function __construct(private NvtClient $nvt) {}

    public function for(string $code): ProductRater
    {
        return match ($code) {
            'gap' => new GapDemonstrationRater,
            'wedding' => new WeddingDemonstrationRater,
            'taxi' => new TaxiQuoteRater($this->nvt, new TaxiMockNvtRater(new MockNvtClient)),
            'private_car' => throw new InvalidArgumentException('Private Car has no authorised rating adapter. It must not be sent through the Taxi NVT product.'),
            default => throw new InvalidArgumentException('No rating adapter is configured for '.$code.'.'),
        };
    }
}
