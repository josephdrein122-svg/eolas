<?php

namespace App\Services\Ingestion;

class IngestionSignature
{
    public function valid(string $secret, string $timestamp, string $body, string $signature): bool
    {
        if ($secret === '' || preg_match('/^\d{10,}$/', $timestamp) !== 1 || preg_match('/^[a-f0-9]{64}$/', $signature) !== 1) {
            return false;
        }

        $age = abs(time() - (int) $timestamp);
        $tolerance = (int) config('integrations.ingestion.tolerance_seconds', 300);

        if ($age > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp."\n".$body, $secret);

        return hash_equals($expected, $signature);
    }
}
