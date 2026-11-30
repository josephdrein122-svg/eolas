<?php

namespace App\Support;

class BrokerReference
{
    /**
     * The broker file reference without the Open GI transaction suffix.
     * DRJX001TX01 becomes DRJX001.
     */
    public static function stem(string $reference): string
    {
        $reference = strtoupper(trim($reference));

        if (preg_match('/^([A-Z]+\d+)TX\d+$/', $reference, $matches) === 1) {
            return $matches[1];
        }

        return $reference;
    }
}
