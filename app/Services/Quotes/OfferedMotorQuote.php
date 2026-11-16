<?php

namespace App\Services\Quotes;

use App\Enums\InsurerOutcome;
use App\Models\InsurerQuoteOption;

class OfferedMotorQuote
{
    public static function allows(InsurerQuoteOption $option): bool
    {
        if ($option->outcome !== InsurerOutcome::Quoted || ! is_numeric($option->total)) {
            return false;
        }

        $total = (float) $option->total;
        $beforeIpt = $option->response_data['pre_ipt_premium'] ?? null;

        return $total !== 1.0 && $total !== 9999.0 && ! (is_numeric($beforeIpt) && (float) $beforeIpt === 1.0);
    }
}
