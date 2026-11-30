<?php

namespace App\Services\Underwriting;

/**
 * Builds the customer-facing signing address.
 * A localhost address is emailed only for local Test E-Sign Delivery.
 */
class SigningLinkAddress
{
    public function base(): ?string
    {
        $configured = trim((string) config('eolas.public_url'));
        $candidate = $configured !== '' ? $configured : trim((string) config('app.url'));

        return $this->acceptable($candidate) ? rtrim($candidate, '/') : null;
    }

    public function testBase(): ?string
    {
        $public = $this->base();

        if ($public !== null) {
            return $public;
        }

        if (! $this->localDebug()) {
            return null;
        }

        $configured = trim((string) config('eolas.public_url'));

        return $this->localTestAddress($configured) ? rtrim($configured, '/') : null;
    }

    public function reason(): string
    {
        return 'A genuine customer invitation can be emailed only when EOLAS_PUBLIC_URL is an HTTPS address that customers can reach. A localhost address is not used for that invitation. Eòlas does not open a public tunnel.';
    }

    public function testReason(): string
    {
        $configured = trim((string) config('eolas.public_url'));

        if ($this->localTestAddress($configured) && ! $this->localDebug()) {
            return 'A localhost signing link is available only for Test E-Sign Delivery when APP_ENV is local and APP_DEBUG is true. A genuine customer invitation still needs a public HTTPS address.';
        }

        if ($this->localDebug() && $this->localish($configured)) {
            return 'Test E-Sign Delivery accepts http://localhost with an optional port, such as http://localhost:8101. Other local addresses are not emailed.';
        }

        return $this->reason();
    }

    public function localTestWarning(): ?string
    {
        $base = $this->testBase();

        if ($base === null || $this->base() !== null) {
            return null;
        }

        return 'The signing link uses '.$base.'. It opens on this computer. A customer invitation uses the public signing address.';
    }

    public function urlFor(string $issuedUrl, bool $localTest = false): ?string
    {
        $base = $localTest ? $this->testBase() : $this->base();
        $path = parse_url($issuedUrl, PHP_URL_PATH);

        if ($base === null || ! is_string($path) || ! preg_match('#^/sign/[A-Za-z0-9]{40,80}$#', $path)) {
            return null;
        }

        return $base.$path;
    }

    private function acceptable(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true)) {
            return false;
        }

        return ! str_ends_with($host, '.local')
            && ! str_ends_with($host, '.test')
            && ! str_ends_with($host, '.localhost');
    }

    private function localDebug(): bool
    {
        return app()->environment('local') && config('app.debug') === true;
    }

    private function localTestAddress(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'http' || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }

        if (strtolower((string) ($parts['host'] ?? '')) !== 'localhost') {
            return false;
        }

        $path = (string) ($parts['path'] ?? '');

        if ($path !== '' && $path !== '/') {
            return false;
        }

        $port = $parts['port'] ?? null;

        return $port === null || ($port >= 1 && $port <= 65535);
    }

    private function localish(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true)
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.localhost');
    }
}
