<?php

namespace App\Support;

class Redactor
{
    /**
     * @var list<string>
     */
    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'secret',
        'signature',
        'licencekey',
        'licence_key',
        'token',
        'api_key',
        'apikey',
        'authorization',
        'mfa_secret',
        'mfa_recovery_codes',
        'card',
        'card_number',
        'pan',
        'cvv',
        'cvc',
        'account_number',
        'sort_code',
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function scrub(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            $normalised = strtolower((string) $key);

            if (self::isSensitive($normalised)) {
                $clean[$key] = '[redacted]';

                continue;
            }

            $clean[$key] = is_array($value) ? self::scrub($value) : $value;
        }

        return $clean;
    }

    private static function isSensitive(string $key): bool
    {
        foreach (self::SENSITIVE_KEYS as $needle) {
            if (str_contains($key, $needle)) {
                return true;
            }
        }

        return false;
    }
}
