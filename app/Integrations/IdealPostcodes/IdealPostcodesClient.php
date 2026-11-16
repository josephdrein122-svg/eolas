<?php

namespace App\Integrations\IdealPostcodes;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Server-side proxy for Ideal Postcodes autocomplete.
 * The key stays in the API request and is never returned to the browser.
 */
class IdealPostcodesClient
{
    /**
     * @return array<string, mixed>
     */
    public function suggestions(string $query): array
    {
        $query = trim($query);

        if ($query === '') {
            return $this->stopped('Enter a postcode to find an address.');
        }

        $response = $this->get((string) config('integrations.providers.ideal_postcodes.autocomplete_url'), [
            'query' => $query,
        ]);

        if (($response['called'] ?? false) !== true || ! isset($response['payload'])) {
            return $response;
        }

        $suggestions = [];

        foreach ($response['payload']['result']['hits'] ?? [] as $hit) {
            if (! is_array($hit)) {
                continue;
            }

            $id = $this->text($hit['id'] ?? null);
            $address = $this->clean($hit['suggestion'] ?? null);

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

        $base = rtrim((string) config('integrations.providers.ideal_postcodes.autocomplete_url'), '/');
        $response = $this->get($base.'/'.rawurlencode($id).'/gbr');

        if (($response['called'] ?? false) !== true || ! isset($response['payload'])) {
            return $response;
        }

        $payload = is_array($response['payload']['result'] ?? null) ? $response['payload']['result'] : [];
        $address = [
            'line_1' => $this->clean($payload['line_1'] ?? null),
            'line_2' => $this->clean($payload['line_2'] ?? null),
            'town' => $this->clean($payload['post_town'] ?? null),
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
        if (! (bool) config('integrations.providers.ideal_postcodes.enabled', false) || $this->key() === '') {
            return $this->stopped('Address lookup is not configured. Enter the address manually.');
        }

        try {
            $response = Http::connectTimeout(3)
                ->timeout(max(1, (int) config('integrations.providers.ideal_postcodes.timeout_seconds', 6)))
                ->acceptJson()
                ->get($url, $query + ['api_key' => $this->key()]);
        } catch (ConnectionException) {
            return [
                'called' => true,
                'message' => 'Address lookup could not be reached. Enter the address manually.',
            ];
        }

        $payload = $response->json();

        if (in_array($response->status(), [401, 402, 403], true)) {
            return [
                'called' => true,
                'message' => 'Address lookup was rejected. Enter the address manually.',
            ];
        }

        if (! $response->successful() || ! is_array($payload) || (isset($payload['code']) && (int) $payload['code'] !== 2000)) {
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
        return trim((string) config('integrations.providers.ideal_postcodes.api_key', ''));
    }

    private function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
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
