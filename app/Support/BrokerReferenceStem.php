<?php

namespace App\Support;

use App\Models\Customer;
use Illuminate\Support\Str;

/**
 * Builds the letter stem of a simulated broker reference from verified name fields.
 *
 * Punctuation, accents and spaces are removed. The stem is the first two surname
 * letters, the first forename letter, then X. A missing letter is replaced with X.
 */
class BrokerReferenceStem
{
    public static function from(?Customer $customer): string
    {
        $surname = self::letters($customer?->last_name ?: $customer?->organisation_name);
        $forename = self::letters($customer?->first_name);
        $surname = substr(str_pad($surname, 2, 'X'), 0, 2);
        $forename = $forename !== '' ? $forename[0] : 'X';

        return $surname.$forename.'X';
    }

    private static function letters(?string $value): string
    {
        $ascii = Str::upper(Str::ascii((string) $value));

        return preg_replace('/[^A-Z]/', '', $ascii) ?? '';
    }
}
