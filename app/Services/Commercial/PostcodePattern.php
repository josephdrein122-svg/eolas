<?php

namespace App\Services\Commercial;

class PostcodePattern
{
    public static function normalize(string $postcode): string
    {
        $compact = strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $postcode));

        if (preg_match('/^([A-Z]{1,2}\d[A-Z\d]?)(\d[A-Z]{2})$/', $compact, $matches) === 1) {
            return $matches[1].' '.$matches[2];
        }

        return strtoupper(trim($postcode));
    }

    public static function outward(string $postcode): ?string
    {
        $normalized = self::normalize($postcode);

        if (preg_match('/^([A-Z]{1,2}\d[A-Z\d]?)/', $normalized, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    public static function district(string $postcode): ?string
    {
        $outward = self::outward($postcode);

        if ($outward === null || preg_match('/^([A-Z]{1,2}\d{1,2})/', $outward, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    public static function area(string $postcode): ?string
    {
        $outward = self::outward($postcode);

        if ($outward === null || preg_match('/^([A-Z]{1,2})/', $outward, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    public static function matches(string $scope, string $pattern, string $postcode): bool
    {
        $pattern = strtoupper(trim($pattern));

        return match ($scope) {
            'full' => self::normalize($pattern) === self::normalize($postcode),
            'outward' => self::outward($postcode) === self::compact($pattern),
            'district' => self::district($postcode) === self::compact($pattern),
            'area' => self::area($postcode) === self::compact($pattern),
            'zone' => in_array(self::area($postcode), self::zoneAreas($pattern), true),
            default => false,
        };
    }

    public static function rank(string $scope): int
    {
        return match ($scope) {
            'full' => 40,
            'outward' => 30,
            'district' => 20,
            'area' => 10,
            'zone' => 5,
            default => 0,
        };
    }

    public static function overlaps(string $leftScope, string $leftPattern, string $rightScope, string $rightPattern): bool
    {
        foreach (self::examples($leftScope, $leftPattern) as $example) {
            if (self::matches($rightScope, $rightPattern, $example)) {
                return true;
            }
        }

        foreach (self::examples($rightScope, $rightPattern) as $example) {
            if (self::matches($leftScope, $leftPattern, $example)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function examples(string $scope, string $pattern): array
    {
        if ($scope === 'zone') {
            return array_map(fn (string $area): string => $area.'1 1AA', self::zoneAreas($pattern));
        }

        $compact = self::compact($pattern);

        return match ($scope) {
            'full' => [self::normalize($pattern)],
            'outward' => [$compact.' 1AA'],
            'district' => [$compact.' 1AA'],
            'area' => [$compact.'1 1AA'],
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    private static function zoneAreas(string $pattern): array
    {
        $areas = array_map(
            fn (string $area): string => strtoupper(trim($area)),
            explode(',', $pattern),
        );

        return array_values(array_filter($areas, fn (string $area): bool => $area !== ''));
    }

    private static function compact(string $pattern): string
    {
        return strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $pattern));
    }
}
