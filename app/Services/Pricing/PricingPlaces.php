<?php

namespace App\Services\Pricing;

use App\Services\Commercial\PostcodePattern;

/**
 * Named places matched from the postcode area already stored on a quotation.
 */
class PricingPlaces
{
    /**
     * @return array<string, list<string>>
     */
    public static function areas(): array
    {
        return [
            'Devon' => ['EX', 'PL', 'TQ'],
            'Cornwall' => ['PL', 'TR'],
            'London' => ['E', 'EC', 'N', 'NW', 'SE', 'SW', 'W', 'WC'],
            'South West' => ['BA', 'BS', 'EX', 'GL', 'PL', 'SN', 'TA', 'TQ', 'TR'],
            'South East' => ['BN', 'CT', 'GU', 'ME', 'OX', 'PO', 'RG', 'RH', 'SL', 'SO', 'TN'],
            'Midlands' => ['B', 'CV', 'DE', 'DY', 'LE', 'NG', 'NN', 'ST', 'WS', 'WV'],
            'North West' => ['BB', 'BL', 'CA', 'CH', 'CW', 'FY', 'L', 'LA', 'M', 'OL', 'PR', 'SK', 'WA', 'WN'],
            'North East' => ['DH', 'DL', 'NE', 'SR', 'TS'],
            'Yorkshire' => ['BD', 'DN', 'HD', 'HG', 'HU', 'HX', 'LS', 'S', 'WF', 'YO'],
            'Scotland' => ['AB', 'DD', 'DG', 'EH', 'FK', 'G', 'HS', 'IV', 'KA', 'KW', 'KY', 'ML', 'PA', 'PH', 'TD', 'ZE'],
            'Wales' => ['CF', 'LD', 'LL', 'NP', 'SA', 'SY'],
        ];
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::areas());
    }

    public static function matches(string $name, ?string $postcode): bool
    {
        if ($postcode === null) {
            return false;
        }

        $areas = self::areas()[self::canonical($name)] ?? null;
        $area = PostcodePattern::area($postcode);

        return $areas !== null && $area !== null && in_array($area, $areas, true);
    }

    public static function canonical(string $name): ?string
    {
        foreach (self::names() as $place) {
            if (mb_strtolower($place) === mb_strtolower(trim($name))) {
                return $place;
            }
        }

        return null;
    }
}
