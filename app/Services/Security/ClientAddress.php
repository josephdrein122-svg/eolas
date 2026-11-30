<?php

namespace App\Services\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class ClientAddress
{
    /**
     * The address the client actually connected from. A forwarded header is trusted only when Cloudflare set it.
     */
    public function from(Request $request): string
    {
        $connecting = trim((string) $request->headers->get('CF-Connecting-IP', ''));
        $ray = trim((string) $request->headers->get('CF-RAY', ''));

        if ($connecting !== '' && $ray !== '' && filter_var($connecting, FILTER_VALIDATE_IP)) {
            return $this->normalise($connecting);
        }

        return $this->normalise((string) $request->server('REMOTE_ADDR', ''));
    }

    /**
     * The public address to show and approve. A browser on this computer is seen as loopback, so the office public address is read from the network.
     */
    public function presented(Request $request): string
    {
        $connected = $this->from($request);

        if ($connected !== '' && ! $this->isLoopback($connected)) {
            return $connected;
        }

        return $this->outboundPublic();
    }

    public function isLoopback(string $ip): bool
    {
        return in_array($this->normalise($ip), ['127.0.0.1', '::1'], true);
    }

    public function isPublic(string $ip): bool
    {
        $ip = $this->normalise($ip);

        return $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    public function outboundPublic(): string
    {
        if (app()->runningUnitTests()) {
            return '';
        }

        $cached = Cache::get('security.outbound_public_ip');

        if (is_string($cached) && $this->isPublic($cached)) {
            return $this->normalise($cached);
        }

        try {
            $response = Http::connectTimeout(2)->timeout(3)->get('https://api.ipify.org');
            $ip = $this->normalise($response->successful() ? $response->body() : '');
        } catch (Throwable) {
            return '';
        }

        if (! $this->isPublic($ip)) {
            return '';
        }

        Cache::put('security.outbound_public_ip', $ip, now()->addMinutes(10));

        return $ip;
    }

    public function normalise(string $ip): string
    {
        $ip = trim($ip);

        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return '';
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = inet_pton($ip);

            if ($packed !== false) {
                $normalised = inet_ntop($packed);

                if (is_string($normalised) && $normalised !== '') {
                    return strtolower($normalised);
                }
            }

            return strtolower($ip);
        }

        return $ip;
    }
}
