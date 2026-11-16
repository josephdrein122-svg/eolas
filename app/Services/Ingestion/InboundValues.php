<?php

namespace App\Services\Ingestion;

use App\Support\Money;
use DateTimeImmutable;

class InboundValues
{
    public static function text(mixed $value, int $limit = 255): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        return mb_substr($text, 0, $limit);
    }

    public static function date(mixed $value): ?string
    {
        $text = self::text($value, 20);

        if ($text === null) {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat('!'.$format, $text);

            if ($parsed instanceof DateTimeImmutable && $parsed->format($format) === $text) {
                return $parsed->format('Y-m-d');
            }
        }

        return null;
    }

    public static function money(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $normalised = str_replace([',', '£', ' '], '', (string) $value);

        if ($normalised === '' || ! is_numeric($normalised)) {
            return null;
        }

        return Money::of($normalised);
    }

    public static function wholeNumber(mixed $value): ?int
    {
        if (! is_int($value) && ! (is_string($value) && preg_match('/^\d{1,4}$/', $value) === 1)) {
            return null;
        }

        return (int) $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function array(array $payload, string $key): array
    {
        $value = $payload[$key] ?? null;

        return is_array($value) ? $value : [];
    }
}
