<?php

namespace App\Services\Commercial;

use App\Models\InsurerAgreement;

/**
 * A scheme-specific arrangement outranks a product-wide one.
 * A named channel or transaction type outranks an arrangement that leaves that dimension open.
 * This order is for display and explanation. It does not change an insurer premium.
 */
class ArrangementPriority
{
    public function score(InsurerAgreement $agreement): int
    {
        return ($agreement->scheme_id ? 4 : 0)
            + ($agreement->channel ? 2 : 0)
            + ($agreement->transaction_type ? 1 : 0);
    }

    public function compare(InsurerAgreement $left, InsurerAgreement $right): int
    {
        $score = $this->score($right) <=> $this->score($left);

        if ($score !== 0) {
            return $score;
        }

        return ($right->effective_from?->timestamp ?? 0) <=> ($left->effective_from?->timestamp ?? 0);
    }
}
