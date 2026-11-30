<?php

namespace App\Services\Rating;

use App\Support\Money;

/**
 * A fixed demonstration premium.
 *
 * The working wedding site prices Wakam, Coplus and Strategic from spreadsheets,
 * including fees and discounts. Those sheets are not stored locally. The older
 * band list has no insurer breakdown, so it is not used here.
 */
class WeddingDemonstrationRater implements ProductRater
{
    public function code(): string
    {
        return 'wedding';
    }

    public function quote(array $answers): RatingResult
    {
        $net = Money::of('40.00');
        $ipt = Money::of('4.80');

        return new RatingResult(
            demonstration: true,
            label: 'Indicative rate. This is not a confirmed insurer quotation.',
            net: $net,
            commission: Money::of('0.00'),
            ipt: $ipt,
            fees: Money::of('0.00'),
            discount: Money::of('0.00'),
            total: Money::sum($net, $ipt),
        );
    }
}
