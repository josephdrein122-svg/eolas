<?php

namespace App\Services\Rating;

use App\Support\Money;

/**
 * A fixed demonstration premium.
 *
 * The working GAP site rates through quoteresponse gap/direct and gap/agg_direct.
 * That source, which returns each insurer premium, fee and claim limit, is not
 * available locally. The older single-price card is a different tariff, so it
 * is not used here.
 */
class GapDemonstrationRater implements ProductRater
{
    public function code(): string
    {
        return 'gap';
    }

    public function quote(array $answers): RatingResult
    {
        $net = Money::of('100.00');
        $ipt = Money::of('12.00');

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
