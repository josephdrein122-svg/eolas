<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\View\View;

/**
 * Local page for one manually reviewed NVT Private Car JSON request.
 * It does not use the Taxi mapper and it does not send anything on display.
 */
class NvtPrivateCarProbeController extends Controller
{
    public function show(): View
    {
        $this->permit();

        return $this->page($this->examplePayload(), null, null);
    }

    public function store(Request $request): View
    {
        $this->permit();
        $raw = (string) $request->input('payload', '');
        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return $this->page($raw, null, 'The payload is not valid JSON. No request was sent.');
        }

        $refusal = $this->refusal($decoded);

        if ($refusal !== null) {
            return $this->page($raw, null, $refusal);
        }

        $url = $this->quoteUrl();

        try {
            $response = Http::connectTimeout(3)
                ->timeout((int) config('integrations.providers.nvt.quote_timeout_seconds', 60))
                ->acceptJson()
                ->asJson()
                ->withBasicAuth($this->username(), $this->password())
                ->post($url, $decoded);
        } catch (ConnectionException $exception) {
            return $this->page($raw, null, 'NVT did not answer: '.$exception->getMessage());
        }

        return $this->page($raw, [
            'status' => $response->status(),
            'body' => $response->body(),
        ], null);
    }

    private function permit(): void
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        abort_unless(auth()->user()?->hasPermission('integrations.uat-rate') === true, 403);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function refusal(array $payload): ?string
    {
        $product = strtoupper(trim((string) ($payload['Product'] ?? '')));
        $vehicleType = strtoupper(trim((string) ($payload['Vehicles'][0]['VehicleType'] ?? '')));
        $source = strtoupper(trim((string) ($payload['Source'] ?? '')));

        if ($product === '' || $vehicleType === '' || $source === '') {
            return 'Product, vehicle type, and source are empty. No request was sent.';
        }

        if ($product === 'TX' || $vehicleType === 'TX' || in_array($source, ['FQT', 'SQT', 'SQC'], true)) {
            return 'Taxi product TX and Taxi sources FQT, SQT, and SQC are not sent for Private Car.';
        }

        if ((string) config('integrations.providers.nvt.environment', 'uat') !== 'uat') {
            return 'Live NVT rating is not authorised. No request was sent.';
        }

        if ($this->quoteUrl() === '' || $this->username() === '' || $this->password() === '') {
            return 'The NVT UAT quote URL or basic authentication is not configured. No request was sent.';
        }

        return null;
    }

    private function quoteUrl(): string
    {
        return trim((string) config('integrations.providers.nvt.endpoints.uat.quote', ''));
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
     * @param  array{status: int, body: string}|null  $result
     */
    private function page(string $payload, ?array $result, ?string $error): View
    {
        return view('integrations.nvt-private-car-probe', [
            'payload' => $payload,
            'endpoint' => $this->quoteUrl() !== '' ? $this->quoteUrl() : 'The UAT quote URL is not configured.',
            'result' => $result,
            'error' => $error,
        ]);
    }

    private function examplePayload(): string
    {
        $encoded = json_encode($this->example(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : '{}';
    }

    /**
     * @return array<string, mixed>
     */
    private function example(): array
    {
        return [
            'Product' => 'MV',
            'ExternalReference' => '',
            'ExternalCustomerRef' => '',
            'Source' => 'GCTM',
            'Contact' => [
                'HouseName' => '',
                'HouseNo' => '',
                'Address1' => '',
                'Address2' => '',
                'Address3' => '',
                'Address4' => '',
                'Address5' => '',
                'Postcode' => '',
                'EmailAddress' => '',
                'TelephoneNumber' => '',
            ],
            'Policies' => [[
                'VehicleID' => '1',
                'CoverType' => '',
                'VolXS' => '',
                'NCB' => '',
                'NCBProtected' => '',
                'InceptDate' => '',
                'PolicyUsages' => [[
                    'DriverID' => '1',
                    'Usage' => '',
                    'TotalMileage' => '',
                ]],
            ]],
            'Vehicles' => [[
                'VehicleID' => '1',
                'VehicleType' => 'PC',
                'VehicleABI' => '',
                'Value' => '',
                'ManufacturedYear' => '',
                'Registration' => '',
                'Seats' => '',
                'LeftHandDrive' => '',
                'Import' => '',
            ]],
            'Drivers' => [[
                'RelationshipToProposer' => 'P',
                'LicenceFromDate' => '',
                'LicenceType' => '',
                'Person' => [
                    'Forename' => '',
                    'Surname' => '',
                    'DateOfBirth' => '',
                    'MainOccupation' => '',
                    'MainEmployment' => '',
                ],
            ]],
        ];
    }
}
