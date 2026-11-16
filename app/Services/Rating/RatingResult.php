<?php

namespace App\Services\Rating;

/**
 * A structured premium result. Demonstration results must stay labelled as such.
 */
class RatingResult
{
    /**
     * @param  list<array{insurer_code: string, status: string, net: string, commission: string, ipt: string, fees: string, discount: string, total: string, note: string}>  $options
     * @param  list<array<string, mixed>>  $insurerResults
     * @param  list<array<string, mixed>>  $addons
     */
    public function __construct(
        public bool $demonstration,
        public string $label,
        public ?string $net,
        public ?string $commission,
        public ?string $ipt,
        public ?string $fees,
        public ?string $discount,
        public ?string $total,
        public array $options = [],
        public array $insurerResults = [],
        public array $addons = [],
        public bool $retrieved = true,
    ) {}
}
