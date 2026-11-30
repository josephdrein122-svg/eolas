<?php

namespace App\Integrations\Nvt;

use App\Enums\IntegrationProvider;
use App\Models\IntegrationAuditEvent;
use App\Support\Redactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Confirmed NVT operations from the original taxi scripts.
 * Quotations, vehicle lookup and enumerations stay off until NVT_ENABLED is set.
 */
class NvtClient
{
    public function __construct(
        private NvtQuoteMapper $quotes,
        private NvtResponseReader $reader,
        private NvtAnswerTranslator $translator,
    ) {}

    /**
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    public function newBusinessQuote(array $answers, ?string $quoteReference = null, ?string $source = null): array
    {
        if (! (bool) config('integrations.providers.nvt.enabled', false)) {
            return $this->call('quote', [], fn (array $payload): array => $payload, false, false);
        }

        if (! (bool) config('integrations.providers.nvt.quote_authorised', false)) {
            $this->audit('quote', 'disabled', [], ['live_call_made' => false], 'NVT quotation is not authorised.');

            return [
                'operation' => 'quote',
                'called' => false,
                'disabled' => true,
                'message' => 'NVT quotation is not authorised. No request was sent.',
            ];
        }

        $lists = $this->translator->listsFrom($this->enumerations(array_values($this->translator->fields())));
        $stripped = $this->translator->withoutUnverified($this->translator->prepare($answers), $lists);
        $prepared = $this->translator->translate($stripped['answers'], $lists);

        if ($prepared['unresolved'] !== []) {
            return $this->blocked('quote', 'A coded answer is not in the confirmed NVT list.', [
                'missing' => $prepared['unresolved'],
            ]);
        }

        $mapped = $this->quotes->map($prepared['answers'], $quoteReference, $source);

        if ($stripped['messages'] !== []) {
            $covered = [
                'Vehicles.0.VehicleKeptDay' => 'Where the vehicle is kept during the day',
                'Vehicles.0.Owner' => 'Registered owner',
                'CompanyDetails.0.LegalType' => 'Proposer legal type',
            ];
            $mapped['missing'] = array_values(array_filter(
                $mapped['missing'],
                function (string $path) use ($covered, $stripped): bool {
                    $label = $covered[$path] ?? null;

                    if ($label === null) {
                        return true;
                    }

                    foreach ($stripped['messages'] as $message) {
                        if (str_starts_with($message, $label)) {
                            return false;
                        }
                    }

                    return true;
                },
            ));
            $mapped['missing'] = array_values(array_unique(array_merge($mapped['missing'], $stripped['messages'])));
        }

        if ($mapped['missing'] !== []) {
            return $this->blocked('quote', 'The quotation is missing answers required by the NVT request.', $mapped);
        }

        if ($this->username() === '' || $this->password() === '') {
            return $this->blocked('quote', 'NVT requires HTTP basic authentication, and it is not configured.', $mapped);
        }

        return $this->call('quote', $mapped['request'], function (array $payload) use ($mapped): array {
            return [
                'operation' => 'quote',
                'called' => true,
                'quotes' => $this->reader->quotes($payload),
                'addons' => $this->reader->addons($payload),
                'request' => $mapped['request'],
            ];
        }, true, null, null, $this->taxiUrl('quote'));
    }

    /**
     * Sends one Private Car quotation. The request must already use a confirmed
     * product code. Product TX is rejected and Taxi quotation is not used.
     *
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    public function privateCarQuote(array $request): array
    {
        $product = strtoupper(trim((string) ($request['Product'] ?? '')));
        $vehicleType = strtoupper(trim((string) ($request['Vehicles'][0]['VehicleType'] ?? '')));

        if ($product === '' || $product === 'TX' || $vehicleType === '' || $vehicleType === 'TX') {
            return $this->blocked('private_car_quote', 'Private Car has no confirmed NVT product mapping. No request was sent, and the Taxi product TX was not used.');
        }

        if ((string) config('integrations.providers.nvt.environment', 'uat') !== 'uat') {
            return $this->blocked('private_car_quote', 'Live NVT Private Car rating is not authorised. No request was sent.');
        }

        if (! (bool) config('integrations.providers.nvt.private_car.activated', false)) {
            return $this->blocked('private_car_quote', 'NVT Private Car is not activated. No request was sent.');
        }

        $username = trim((string) config('integrations.providers.nvt.private_car.username', ''));
        $password = (string) config('integrations.providers.nvt.private_car.password', '');
        $quoteUrl = trim((string) config('integrations.providers.nvt.private_car.quote_url', ''));

        return $this->call(
            'quote',
            $request,
            fn (array $payload): array => $this->privateCarResult($request, $payload),
            true,
            true,
            'private_car_quote',
            $quoteUrl !== '' ? $quoteUrl : null,
            $username !== '' ? $username : null,
            $username !== '' ? $password : null,
        );
    }

    /**
     * Reads MV enumeration lists. Taxi enumerations stay on product TX.
     *
     * @param  list<string>  $types
     * @return array<string, mixed>
     */
    public function privateCarEnumerations(array $types): array
    {
        $product = strtoupper(trim((string) config('integrations.providers.nvt.private_car.product_code', '')));
        $environment = (string) config('integrations.providers.nvt.environment', 'uat');

        if ($product === '' || $product === 'TX') {
            return ['called' => false, 'message' => 'Private Car product MV is not configured. No enumeration was requested.'];
        }

        if ($environment !== 'uat') {
            return ['called' => false, 'message' => 'Private Car enumerations are only requested in UAT. No enumeration was requested.'];
        }

        $results = [];

        foreach (array_values(array_unique($types)) as $type) {
            $results[$type] = $this->call('enumeration', [
                'Type' => $type,
                'Product' => $product,
                'Intermediary' => (string) config('integrations.providers.nvt.private_car.intermediary', 'G2I'),
            ], fn (array $payload): array => [
                'operation' => 'enumeration',
                'called' => true,
                'type' => $type,
                'product' => $product,
                'enumerations' => $this->reader->enumerations($payload),
                'message' => $this->reader->providerMessage($payload),
            ], true, true, 'private_car_enumeration');
        }

        return [
            'called' => true,
            'product' => $product,
            'intermediary' => (string) config('integrations.providers.nvt.private_car.intermediary', 'G2I'),
            'types' => $results,
        ];
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function privateCarResult(array $request, array $payload): array
    {
        $quotes = $this->reader->quotes($payload);
        $result = [
            'operation' => 'private_car_quote',
            'called' => true,
            'quotes' => $quotes,
            'request' => $request,
        ];

        if ($quotes === []) {
            $result['failure'] = 'validation';
            $result['message'] = $this->reader->providerMessage($payload) ?? 'NVT did not return an insurer decision.';
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function vehicleLookup(string $registration): array
    {
        $registration = strtoupper(trim($registration));

        if ($registration === '') {
            return $this->blocked('vehicle', 'A registration is required.');
        }

        if (! (bool) config('integrations.providers.nvt.vehicle_lookup_enabled', false)) {
            return [
                'operation' => 'vehicle',
                'called' => false,
                'disabled' => true,
                'message' => 'Vehicle lookup is switched off. No request was sent.',
            ];
        }

        return $this->call('vehicle', [
            'Registration' => $registration,
            'Intermediary' => (string) config('integrations.providers.nvt.intermediary', 'riviera'),
        ], fn (array $payload): array => [
            'operation' => 'vehicle',
            'called' => true,
            'vehicle' => $this->reader->vehicle($payload),
        ], true, true, null, $this->taxiUrl('vehicle'));
    }

    /**
     * @return array<string, mixed>
     */
    public function enumeration(string $type): array
    {
        if (! in_array($type, $this->enumerationTypes(), true)) {
            return $this->blocked('enumeration', 'That enumeration is not one of the confirmed taxi lists.');
        }

        $cached = $this->cachedEnumeration($type);

        if (is_array($cached)) {
            return $cached;
        }

        $result = $this->call('enumeration', $this->enumerationRequest($type), fn (array $payload): array => [
            'operation' => 'enumeration',
            'called' => true,
            'type' => $type,
            'enumerations' => $this->reader->enumerations($payload),
        ], true, null, null, $this->taxiUrl('enumeration'));

        $this->rememberEnumeration($type, $result);

        return $result;
    }

    /**
     * Loads several coded lists together so a quote page does not wait on them one at a time.
     *
     * @param  list<string>  $types
     * @return array<string, array<string, mixed>>
     */
    /**
     * @param  list<string>  $types
     * @return array<string, array<string, mixed>>
     */
    public function cachedEnumerations(array $types): array
    {
        $results = [];

        foreach (array_values(array_unique($types)) as $type) {
            $cached = $this->cachedEnumeration($type);

            if (is_array($cached)) {
                $results[$type] = $cached;
            }
        }

        return $results;
    }

    public function enumerations(array $types): array
    {
        $results = [];
        $missing = [];

        foreach (array_values(array_unique($types)) as $type) {
            if (! in_array($type, $this->enumerationTypes(), true)) {
                $results[$type] = $this->blocked('enumeration', 'That enumeration is not one of the confirmed taxi lists.');

                continue;
            }

            $cached = $this->cachedEnumeration($type);

            if (is_array($cached)) {
                $results[$type] = $cached;

                continue;
            }

            $missing[] = $type;
        }

        if ($missing === [] || ! (bool) config('integrations.providers.nvt.enabled', false)) {
            foreach ($missing as $type) {
                $results[$type] = $this->enumeration($type);
            }

            return $results;
        }

        $environment = $this->taxiEnvironment();
        $url = (string) ($this->taxiUrl('enumeration') ?? '');

        if (! in_array($environment, ['uat', 'live'], true) || $url === '' || $this->username() === '' || $this->password() === '') {
            foreach ($missing as $type) {
                $results[$type] = $this->enumeration($type);
            }

            return $results;
        }

        $responses = Http::pool(function (Pool $pool) use ($missing, $url): array {
            $requests = [];

            foreach ($missing as $type) {
                $requests[] = $pool->as($type)
                    ->connectTimeout(3)
                    ->timeout($this->timeout('enumeration'))
                    ->acceptJson()
                    ->asJson()
                    ->withBasicAuth($this->username(), $this->password())
                    ->post($url, $this->enumerationRequest($type));
            }

            return $requests;
        });

        foreach ($missing as $type) {
            $results[$type] = $this->enumerationFromResponse($type, $responses[$type] ?? null);
        }

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    public function licensingAuthorities(): array
    {
        return $this->enumeration('TaxiLicenceAuth');
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  callable(array<string, mixed>): array<string, mixed>  $parse
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function taxiEnvironment(): string
    {
        $chosen = (string) config('integrations.providers.nvt.taxi_environment', '');

        if (! in_array($chosen, ['uat', 'live'], true)) {
            $chosen = (string) config('integrations.providers.nvt.environment', 'uat');
        }

        return in_array($chosen, ['uat', 'live'], true) ? $chosen : 'uat';
    }

    private function taxiUrl(string $operation): ?string
    {
        $url = trim((string) config('integrations.providers.nvt.endpoints.'.$this->taxiEnvironment().'.'.$operation, ''));

        if ($url !== '') {
            return $url;
        }

        $fallback = trim((string) config('integrations.providers.nvt.endpoints.'.config('integrations.providers.nvt.environment', 'uat').'.'.$operation, ''));

        return $fallback !== '' ? $fallback : null;
    }

    private function call(string $operation, array $request, callable $parse, bool $requireAuthentication = false, ?bool $enabled = null, ?string $auditOperation = null, ?string $urlOverride = null, ?string $username = null, ?string $password = null): array
    {
        $recorded = $auditOperation ?? $operation;
        $enabled ??= (bool) config('integrations.providers.nvt.enabled', false);

        if (! $enabled) {
            $this->audit($recorded, 'disabled', $request, ['live_call_made' => false], 'NVT is disabled.');

            return [
                'operation' => $operation,
                'called' => false,
                'disabled' => true,
                'message' => 'NVT is disabled. No request was sent.',
            ];
        }

        $environment = (string) config('integrations.providers.nvt.environment', 'uat');
        $url = $urlOverride !== null && $urlOverride !== ''
            ? $urlOverride
            : (string) config('integrations.providers.nvt.endpoints.'.$environment.'.'.$operation, '');

        if (! in_array($environment, ['uat', 'live'], true) || $url === '') {
            $this->audit($recorded, 'blocked', $request, ['live_call_made' => false], 'The NVT endpoint is not configured.');

            return [
                'operation' => $operation,
                'called' => false,
                'disabled' => false,
                'message' => 'The NVT '.$environment.' endpoint is not configured.',
            ];
        }

        try {
            $timeout = $this->timeout($operation);
            $pending = Http::connectTimeout(3)->timeout($timeout)->acceptJson()->asJson();

            $basicUser = $username ?? $this->username();
            $basicPassword = $password ?? $this->password();

            if ($basicUser !== '' && $basicPassword !== '') {
                $pending = $pending->withBasicAuth($basicUser, $basicPassword);
            } elseif ($requireAuthentication) {
                return $this->blocked($operation, 'NVT requires HTTP basic authentication, and it is not configured.');
            }

            $response = $pending->post($url, $request);
        } catch (ConnectionException $exception) {
            $timedOut = str_contains(strtolower($exception->getMessage()), 'timed out')
                || str_contains($exception->getMessage(), 'cURL error 28');
            $this->audit($recorded, 'failed', $request, ['live_call_made' => true], $exception->getMessage());

            return [
                'operation' => $operation,
                'called' => true,
                'failure' => $timedOut ? 'timeout' : 'connection',
                'message' => $timedOut ? 'NVT timed out before an insurer decision.' : 'NVT could not be reached.',
            ];
        }

        if (in_array($response->status(), [401, 403], true)) {
            $message = $recorded === 'private_car_quote'
                ? 'NVT rejected the request. '.$this->providerText($response)
                : 'NVT rejected the request.';
            $this->audit($recorded, 'unauthorised', $request, [
                'live_call_made' => true,
                'http_status' => $response->status(),
            ], $message);

            return [
                'operation' => $operation,
                'called' => true,
                'message' => $message,
                'http_status' => $response->status(),
            ];
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            $message = $recorded === 'private_car_quote'
                ? 'NVT returned a response that could not be read. '.$this->providerText($response)
                : 'NVT returned a response that could not be read.';
            $this->audit($recorded, 'malformed', $request, [
                'live_call_made' => true,
                'http_status' => $response->status(),
            ], $message);

            return [
                'operation' => $operation,
                'called' => true,
                'message' => $message,
                'http_status' => $response->status(),
            ];
        }

        $this->audit($recorded, $response->successful() ? 'completed' : 'failed', $request, [
            'live_call_made' => true,
            'http_status' => $response->status(),
            'payload' => $payload,
        ], $response->successful() ? null : 'NVT returned an unsuccessful response.');

        if (! $response->successful()) {
            $quotes = $operation === 'quote' ? $this->reader->quotes($payload) : [];
            $providerText = $recorded === 'private_car_quote' ? $this->providerText($response) : '';
            $result = [
                'operation' => $operation,
                'called' => true,
                'failure' => $quotes === [] ? ($response->status() >= 500 ? 'technical' : 'validation') : null,
                'message' => $quotes === []
                    ? ($response->status() >= 500
                        ? trim('NVT returned an unsuccessful response. '.$providerText)
                        : trim('NVT rejected the quotation before an insurer decision. '.$providerText))
                    : 'NVT returned insurer results with an unsuccessful HTTP status.',
                'http_status' => $response->status(),
            ];

            if ($quotes !== []) {
                $result['quotes'] = $quotes;
            }

            return $result;
        }

        return $parse($payload);
    }

    /**
     * @param  array<string, mixed>  $mapped
     * @return array<string, mixed>
     */
    private function blocked(string $operation, string $message, array $mapped = []): array
    {
        return [
            'operation' => $operation,
            'called' => false,
            'disabled' => false,
            'message' => $message,
            'missing' => $mapped['missing'] ?? [],
            'request' => $mapped['request'] ?? [],
            'unverified_sections' => $mapped['unverified_sections'] ?? [],
            'unplaced' => $mapped['unplaced'] ?? [],
            'omitted' => $mapped['omitted'] ?? [],
        ];
    }

    private function providerText(Response $response): string
    {
        $body = trim($response->body());
        $body = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[redacted]', $body) ?? $body;

        if (strlen($body) > 800) {
            $body = substr($body, 0, 800);
        }

        return 'HTTP '.$response->status().($body === '' ? '' : ' '.$body);
    }

    private function timeout(string $operation): int
    {
        [$key, $default] = match ($operation) {
            'quote' => ['quote_timeout_seconds', 60],
            'enumeration' => ['enumeration_timeout_seconds', 8],
            default => ['lookup_timeout_seconds', 30],
        };

        return max(1, (int) config('integrations.providers.nvt.'.$key, $default));
    }

    /**
     * @return list<string>
     */
    private function enumerationTypes(): array
    {
        return [
            'Usage',
            'NCBType',
            'CoverType',
            'VehicleKeptNight',
            'Keeper',
            'Seats',
            'RelationshipToProposer',
            'LicenceType',
            'QualificationCode',
            'MaritalStatus',
            'MainEmploymentCategory',
            'TaxiLicenceAuth',
            'Occupation',
            'Employer',
            'CompanyType',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function enumerationRequest(string $type): array
    {
        return [
            'Type' => $type,
            'Product' => 'TX',
            'Intermediary' => (string) config('integrations.providers.nvt.intermediary', 'riviera'),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cachedEnumeration(string $type): ?array
    {
        if (app()->runningUnitTests()) {
            return null;
        }

        $cached = Cache::get($this->enumerationCacheKey($type));

        return is_array($cached) && ($cached['enumerations'] ?? []) !== [] ? $cached : null;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function rememberEnumeration(string $type, array $result): void
    {
        if (app()->runningUnitTests() || ($result['enumerations'] ?? []) === []) {
            return;
        }

        Cache::put($this->enumerationCacheKey($type), $result, now()->addHours(12));
    }

    public function enumerationCacheKey(string $type): string
    {
        $url = (string) ($this->taxiUrl('enumeration') ?? '');

        return 'nvt.enumeration.'.sha1($url.'|'.$type);
    }

    /**
     * @return array<string, mixed>
     */
    private function enumerationFromResponse(string $type, mixed $response): array
    {
        $request = $this->enumerationRequest($type);

        if ($response instanceof ConnectionException) {
            $this->audit('enumeration', 'failed', $request, ['live_call_made' => true], $response->getMessage());

            return [
                'operation' => 'enumeration',
                'called' => true,
                'type' => $type,
                'enumerations' => [],
                'message' => 'NVT could not be reached.',
            ];
        }

        if (! $response instanceof Response) {
            return [
                'operation' => 'enumeration',
                'called' => true,
                'type' => $type,
                'enumerations' => [],
                'message' => 'NVT could not be reached.',
            ];
        }

        if (in_array($response->status(), [401, 403], true)) {
            $this->audit('enumeration', 'unauthorised', $request, [
                'live_call_made' => true,
                'http_status' => $response->status(),
            ], 'NVT rejected the request.');

            return [
                'operation' => 'enumeration',
                'called' => true,
                'type' => $type,
                'enumerations' => [],
                'message' => 'NVT rejected the request.',
                'http_status' => $response->status(),
            ];
        }

        $payload = $response->json();

        if (! is_array($payload) || ! $response->successful()) {
            $this->audit('enumeration', 'failed', $request, [
                'live_call_made' => true,
                'http_status' => $response->status(),
            ], 'NVT returned an unsuccessful response.');

            return [
                'operation' => 'enumeration',
                'called' => true,
                'type' => $type,
                'enumerations' => [],
                'message' => 'NVT returned an unsuccessful response.',
                'http_status' => $response->status(),
            ];
        }

        $result = [
            'operation' => 'enumeration',
            'called' => true,
            'type' => $type,
            'enumerations' => $this->reader->enumerations($payload),
        ];
        $this->audit('enumeration', 'completed', $request, [
            'live_call_made' => true,
            'http_status' => $response->status(),
            'payload' => $payload,
        ], null);
        $this->rememberEnumeration($type, $result);

        return $result;
    }

    private function username(): string
    {
        return trim((string) config('integrations.providers.nvt.username', ''));
    }

    private function password(): string
    {
        return (string) config('integrations.providers.nvt.password', '');
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $response
     */
    private function audit(string $operation, string $status, array $request, array $response, ?string $error): void
    {
        if (is_string($error) && mb_strlen($error) > 255) {
            $response['error_detail'] = $error;
            $error = 'The full provider message is stored in the audit response.';
        }

        IntegrationAuditEvent::query()->create([
            'provider' => IntegrationProvider::Nvt,
            'operation' => 'nvt.'.$operation,
            'status' => $status,
            'request_meta' => Redactor::scrub($request + ['live_call_made' => $response['live_call_made'] ?? false]),
            'response_meta' => Redactor::scrub($response),
            'error_message' => $error,
            'occurred_at' => now(),
        ]);
    }
}
