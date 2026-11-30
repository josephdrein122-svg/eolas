<?php

namespace App\Support;

/**
 * Private-car cover stored on quotations and underwriter responses.
 * Keys match the motor risk catalogue.
 */
final class MotorCoverType
{
    public const Comprehensive = 'comprehensive';

    public const ThirdPartyFireTheft = 'third_party_fire_theft';

    public const ThirdParty = 'third_party';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::Comprehensive => 'Comprehensive (Comp)',
            self::ThirdPartyFireTheft => 'Third Party, Fire and Theft (TPFT)',
            self::ThirdParty => 'Third Party Only (TPO)',
        ];
    }

    public static function label(mixed $value): string
    {
        $key = self::normalise($value);

        if ($key !== null) {
            return self::options()[$key];
        }

        $text = trim((string) $value);

        return $text !== '' ? $text : 'Not stated';
    }

    public static function normalise(mixed $value): ?string
    {
        $text = self::flatten($value);

        if ($text === '') {
            return null;
        }

        foreach (self::aliases() as $alias => $key) {
            if ($text === $alias || self::contains($text, $alias)) {
                return $key;
            }
        }

        return null;
    }

    public static function appears(string $key, string $source): bool
    {
        $text = self::flatten($source);

        foreach (self::aliases() as $alias => $aliasKey) {
            if ($aliasKey === $key && self::contains($text, $alias)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private static function aliases(): array
    {
        return [
            'fully comprehensive' => self::Comprehensive,
            'fully comp' => self::Comprehensive,
            'comprehensive' => self::Comprehensive,
            'third party fire and theft' => self::ThirdPartyFireTheft,
            'third party fire theft' => self::ThirdPartyFireTheft,
            'tpft' => self::ThirdPartyFireTheft,
            'third party only' => self::ThirdParty,
            'tpo' => self::ThirdParty,
            'comp' => self::Comprehensive,
            'third party' => self::ThirdParty,
        ];
    }

    private static function contains(string $text, string $alias): bool
    {
        if ($alias === 'third party') {
            return preg_match('/\bthird party(?! fire)\b/', $text) === 1;
        }

        return preg_match('/\b'.preg_quote($alias, '/').'\b/', $text) === 1;
    }

    private static function flatten(mixed $value): string
    {
        $text = strtolower(trim((string) $value));
        $text = str_replace(['&', ',', '-', '_', '/', '(', ')'], ' ', $text);
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        return trim($text);
    }
}
