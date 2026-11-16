<?php

namespace App\Integrations\GetAddress;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Server-side proxy for the UK getAddress.io autocomplete and get operations.
 * Current UK documentation uses GET /autocomplete/{term} and GET /get/{id},
 * with the key only in the api-key query parameter. all=true returns every
 * suggestion when the term contains a postcode. A fallback key in a response
 * is discarded before anything is returned to the browser.
 */
class GetAddressClient
{
    /**
     * @return array<string, mixed>
     */
    public function suggestions(string $postcode): array
    {
        $postcode = $this->postcode($postcode);

        if ($postcode === '') {
            return $this->stopped('Enter a postcode to find an address.');
        }

        $response = $this->get(rtrim((string) config('integrations.providers.getaddress.autocomplete_url'), '/').'/'.rawurlencode($postcode), [
            'all' => 'true',
        ]);

        if (($response['called'] ?? false) !== true || ! isset($response['payload'])) {
            return $response;
        }

        unset($response['payload']['fallback']);
        $suggestions = [];

        foreach ($response['payload']['suggestions'] ?? [] as $suggestion) {
            if (! is_array($suggestion)) {
                continue;
            }

            $id = $this->text($suggestion['id'] ?? null);
            $address = $this->clean($suggestion['address'] ?? null);

            if ($id === null || $address === null) {
                continue;
            }

            $suggestions[] = ['id' => $id, 'address' => $address];
        }

        return [
            'called' => true,
            'suggestions' => $suggestions,
            'message' => $suggestions === [] ? 'No addresses were found for that postcode. Enter the address manually.' : 'Select the correct address.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function retrieve(string $id): array
    {
        $id = trim($id);

        if (preg_match('/^[A-Za-z0-9._~-]{1,200}$/', $id) !== 1) {
            return $this->stopped('That address could not be retrieved. Enter the address manually.');
        }

        $response = $this->get(rtrim((string) config('integrations.providers.getaddress.retrieve_url'), '/').'/'.rawurlencode($id));

        if (($response['called'] ?? false) !== true || ! isset($response['payload'])) {
            return $response;
        }

        $payload = is_array($response['payload']) ? $response['payload'] : [];
        $address = [
            'line_1' => $this->clean($payload['line_1'] ?? null),
            'line_2' => $this->secondaryLine($payload),
            'town' => $this->clean($payload['town_or_city'] ?? null),
            'county' => $this->clean($payload['county'] ?? null),
            'postcode' => $this->clean($payload['postcode'] ?? null),
        ];

        if ($address['line_1'] === null && $address['postcode'] === null) {
            return [
                'called' => true,
                'address' => null,
                'message' => 'The selected address did not include enough detail. Enter it manually.',
            ];
        }

        return [
            'called' => true,
            'address' => $address,
            'message' => 'The address was found. You can edit it before continuing.',
        ];
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function get(string $url, array $query = []): array
    {
        if (! (bool) config('integrations.providers.getaddress.enabled', false) || $this->key() === '') {
            return $this->stopped('Address lookup is not configured. Enter the address manually.');
        }

        try {
            $response = Http::connectTimeout(3)
                ->timeout(max(1, (int) config('integrations.providers.getaddress.timeout_seconds', 6)))
                ->acceptJson()
                ->get($url, $query + ['api-key' => $this->key()]);
        } catch (ConnectionException) {
            return [
                'called' => true,
                'message' => 'Address lookup could not be reached. Enter the address manually.',
            ];
        }

        if (in_array($response->status(), [401, 403], true)) {
            return [
                'called' => true,
                'message' => 'Address lookup was rejected. Enter the address manually.',
            ];
        }

        $payload = $response->json();

        if (! $response->successful() || ! is_array($payload)) {
            return [
                'called' => true,
                'message' => 'Address lookup did not return a result. Enter the address manually.',
            ];
        }

        return ['called' => true, 'payload' => $payload];
    }

    /**
     * @return array<string, mixed>
     */
    private function stopped(string $message): array
    {
        return [
            'called' => false,
            'suggestions' => [],
            'address' => null,
            'message' => $message,
        ];
    }

    private function key(): string
    {
        return trim((string) config('integrations.providers.getaddress.api_key', ''));
    }

    private function postcode(string $postcode): string
    {
        return strtoupper(trim($postcode));
    }

    private function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function secondaryLine(array $payload): ?string
    {
        $town = $this->normalise($payload['town_or_city'] ?? null);
        $line1 = $this->normalise($payload['line_1'] ?? null);
        $candidates = [
            $payload['line_2'] ?? null,
            $payload['sub_building_name'] ?? null,
            $payload['dependent_thoroughfare'] ?? null,
            $payload['line_3'] ?? null,
            $payload['locality'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $clean = $this->clean($candidate);

            if ($clean === null) {
                continue;
            }

            $normalised = $this->normalise($clean);

            if ($normalised === '' || $normalised === $town || $normalised === $line1) {
                continue;
            }

            if ($line1 !== '' && str_contains($line1, $normalised)) {
                continue;
            }

            return $clean;
        }

        return null;
    }

    private function normalise(mixed $value): string
    {
        return strtolower((string) ($this->clean($value) ?? ''));
    }

    private function clean(mixed $value): ?string
    {
        $text = $this->text($value);

        if ($text === null) {
            return null;
        }

        $text = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[&\'"]/', ' ', $text)));

        return $text === '' ? null : $text;
    }
}
