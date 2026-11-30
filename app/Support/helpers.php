<?php

use App\Models\Brand;
use App\Services\Quotes\PublicCarJourney;
use App\Support\Money;
use Illuminate\Support\Carbon;

if (! function_exists('money')) {
    function money(?string $amount): string
    {
        return Money::format($amount);
    }
}

if (! function_exists('public_car_journey')) {
    function public_car_journey(?Brand $brand): ?string
    {
        return app(PublicCarJourney::class)->url($brand);
    }
}

if (! function_exists('uk_date')) {
    function uk_date(mixed $date): string
    {
        if ($date === null || $date === '') {
            return '—';
        }

        return Carbon::parse($date)
            ->timezone(config('eolas.display_timezone'))
            ->format('d/m/Y');
    }
}

if (! function_exists('uk_datetime')) {
    function uk_datetime(mixed $date): string
    {
        if ($date === null || $date === '') {
            return '—';
        }

        return Carbon::parse($date)
            ->timezone(config('eolas.display_timezone'))
            ->format('d/m/Y H:i');
    }
}

if (! function_exists('safe_hex')) {
    function safe_hex(?string $colour, string $fallback = '#0a5769'): string
    {
        return is_string($colour) && preg_match('/^#[0-9a-fA-F]{6}$/', $colour) === 1
            ? $colour
            : $fallback;
    }
}

if (! function_exists('eolas_logo')) {
    function eolas_logo(): string
    {
        $path = str_replace('\\', '/', (string) config('eolas.branding.logo'));
        $directory = dirname($path);
        $file = rawurlencode(basename($path));

        return asset(($directory === '.' ? '' : $directory.'/').$file);
    }
}

if (! function_exists('hex_is_dark')) {
    function hex_is_dark(?string $colour): bool
    {
        $hex = ltrim(safe_hex($colour, '#ffffff'), '#');
        $red = hexdec(substr($hex, 0, 2));
        $green = hexdec(substr($hex, 2, 2));
        $blue = hexdec(substr($hex, 4, 2));

        return ((0.299 * $red) + (0.587 * $green) + (0.114 * $blue)) < 150;
    }
}
