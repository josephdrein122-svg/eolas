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

    public static function minus(string $left, string $right): string
    {
        $value = BigDecimal::of($left)->minus(BigDecimal::of($right));

        if ($value->isNegative()) {
            return '0.00';
        }

        return (string) $value->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * Percentage of a money amount, rounded half-up to pence.
     */
    public static function percentOf(string $base, string $percent): string
    {
        return (string) BigDecimal::of($base)
            ->multipliedBy(BigDecimal::of($percent))
            ->dividedBy('100', 2, RoundingMode::HalfUp);
    }

    public static function greaterThan(string $left, string $right): bool
    {
        return BigDecimal::of($left)->compareTo(BigDecimal::of($right)) === 1;
    }

    public static function format(?string $amount): string
    {
        if ($amount === null || $amount === '') {
            return '—';
        }

        return '£'.number_format((float) self::of($amount), 2);
    }
}
