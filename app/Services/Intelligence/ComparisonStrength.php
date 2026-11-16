<?php

namespace App\Services\Intelligence;

/**
 * Compares two recorded risks. A blank historical field is unknown, not a match.
 */
class ComparisonStrength
{
    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $historical
     * @return array{strength: string, factors: list<string>, differences: list<string>}
     */
    public function classify(array $current, array $historical): array
    {
        $factors = [];
        $differences = [];
        $populated = 0;

        $sport = $this->pair($current, $historical, 'sporting_profession');
        if ($sport['historical'] !== '') {
            $populated++;
            if ($sport['current'] !== '' && $sport['current'] === $sport['historical']) {
                $factors[] = 'Sporting profession matches';
            } elseif ($sport['current'] !== '' && $sport['current'] !== $sport['historical']) {
                $differences[] = 'Sporting profession differs';
            }
        }

        $cover = $this->pair($current, $historical, 'cover_type');
        if ($cover['historical'] !== '') {
            $populated++;
            if ($cover['current'] !== '' && $cover['current'] === $cover['historical']) {
                $factors[] = 'Cover type matches';
            } elseif ($cover['current'] !== '') {
                $differences[] = 'Cover type differs';
            }
        }

        if ($this->filled($historical, 'vehicle_value')) {
            $populated++;
            if ($this->withinRatio($current, $historical, 'vehicle_value', 0.3)) {
                $factors[] = 'Vehicle value is within 30 percent';
            } elseif ($this->filled($current, 'vehicle_value')) {
                $differences[] = 'Vehicle value differs by more than 30 percent';
            }
        }

        if ($this->filled($historical, 'ncb_years')) {
            $populated++;
            if ($this->withinAbsolute($current, $historical, 'ncb_years', 2)) {
                $factors[] = 'No-claims bonus is within two years';
            } elseif ($this->filled($current, 'ncb_years')) {
                $differences[] = 'No-claims bonus differs by more than two years';
            }
        }

        if ($this->filled($historical, 'driver_age')) {
            $populated++;
            if ($this->withinAbsolute($current, $historical, 'driver_age', 5)) {
                $factors[] = 'Driver age is within five years';
            } elseif ($this->filled($current, 'driver_age')) {
                $differences[] = 'Driver age differs by more than five years';
            }
        }

        if ($this->filled($historical, 'driving_experience')) {
            $populated++;
            if ($this->withinAbsolute($current, $historical, 'driving_experience', 2)) {
                $factors[] = 'Driving experience is within two years';
            } elseif ($this->filled($current, 'driving_experience')) {
                $differences[] = 'Driving experience differs by more than two years';
            }
        }

        if ($this->filled($historical, 'annual_mileage')) {
            $populated++;
            if ($this->withinRatio($current, $historical, 'annual_mileage', 0.2)) {
                $factors[] = 'Annual mileage is within 20 percent';
            } elseif ($this->filled($current, 'annual_mileage')) {
                $differences[] = 'Annual mileage differs by more than 20 percent';
            }
        }

        foreach ([
            'claims' => 'Claims answer',
            'convictions' => 'Convictions answer',
            'business_use' => 'Business use',
            'location_area' => 'Risk location',
        ] as $key => $label) {
            if (! $this->filled($historical, $key)) {
                continue;
            }

            $populated++;
            $left = $this->text($current, $key);
            $right = $this->text($historical, $key);

            if ($left !== '' && $left === $right) {
                $factors[] = $label.' matches';
            } elseif ($left !== '') {
                $differences[] = $label.' differs';
            }
        }

        if ($populated < 2 && ! in_array('Sporting profession matches', $factors, true)) {
            return ['strength' => 'insufficient', 'factors' => $factors, 'differences' => $differences];
        }

        $sportDiffers = in_array('Sporting profession differs', $differences, true);
        $matches = count($factors);
        $otherMatches = $matches - (in_array('Sporting profession matches', $factors, true) ? 1 : 0);

        if ($sportDiffers) {
            return ['strength' => 'insufficient', 'factors' => $factors, 'differences' => $differences];
        }

        if (in_array('Sporting profession matches', $factors, true) && $otherMatches >= 2 && $differences === []) {
            return ['strength' => 'strong', 'factors' => $factors, 'differences' => $differences];
        }

        if (in_array('Sporting profession matches', $factors, true) || ($matches >= 2 && count($differences) <= 1)) {
            return ['strength' => 'partial', 'factors' => $factors, 'differences' => $differences];
        }

        return ['strength' => 'insufficient', 'factors' => $factors, 'differences' => $differences];
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $historical
     * @return array{current: string, historical: string}
     */
    private function pair(array $current, array $historical, string $key): array
    {
        return [
            'current' => $this->text($current, $key),
            'historical' => $this->text($historical, $key),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function filled(array $values, string $key): bool
    {
        return $this->text($values, $key) !== '';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function text(array $values, string $key): string
    {
        return strtolower(trim((string) ($values[$key] ?? '')));
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $historical
     */
    private function withinRatio(array $current, array $historical, string $key, float $ratio): bool
    {
        if (! is_numeric($current[$key] ?? null) || ! is_numeric($historical[$key] ?? null)) {
            return false;
        }

        $base = (float) $current[$key];
        $other = (float) $historical[$key];

        return $base > 0 && $other > 0 && abs($base - $other) / $base <= $ratio;
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $historical
     */
    private function withinAbsolute(array $current, array $historical, string $key, float $gap): bool
    {
        if (! is_numeric($current[$key] ?? null) || ! is_numeric($historical[$key] ?? null)) {
            return false;
        }

        return abs((float) $current[$key] - (float) $historical[$key]) <= $gap;
    }
}
