<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

class Money
{
    public static function of(mixed $amount): ?string
    {
        if ($amount === null || $amount === '') {
            return null;
        }

        return (string) BigDecimal::of((string) $amount)->toScale(2, RoundingMode::HalfUp);
    }

    public static function sum(?string ...$amounts): string
    {
        $total = BigDecimal::zero();

        foreach ($amounts as $amount) {
            $total = $total->plus(BigDecimal::of($amount ?? '0'));
        }

        return (string) $total->toScale(2, RoundingMode::HalfUp);
    }

    public static function format(?string $amount): string
    {
        if ($amount === null || $amount === '') {
            return '—';
        }

        return '£'.number_format((float) self::of($amount), 2);
    }
}
