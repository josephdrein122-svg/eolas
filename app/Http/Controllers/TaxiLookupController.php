<?php

namespace App\Http\Controllers;

use App\Integrations\Nvt\NvtClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaxiLookupController extends Controller
{
    public function vehicle(Request $request, NvtClient $nvt): JsonResponse
    {
        $data = $request->validate([
            'registration' => ['required', 'string', 'max:20'],
        ]);

        if (! (bool) config('integrations.providers.nvt.vehicle_lookup_enabled', false)) {
            return response()->json([
                'labelled_mock' => true,
                'called' => false,
                'message' => 'Vehicle lookup is switched off, so no vehicle record was retrieved. Enter the details yourself.',
                'vehicle' => null,
            ]);
        }

        $result = $nvt->vehicleLookup($data['registration']);

        if (($result['called'] ?? false) !== true) {
            return response()->json([
                'labelled_mock' => false,
                'called' => false,
                'message' => (string) ($result['message'] ?? 'NVT was not called.'),
                'vehicle' => null,
            ]);
        }

        $vehicle = is_array($result['vehicle'] ?? null) ? $result['vehicle'] : null;

        if (($vehicle['status'] ?? null) !== 'Success' || ! $this->hasVehicleDetail($vehicle)) {
            return response()->json([
                'labelled_mock' => false,
                'called' => true,
                'message' => (string) ($vehicle['message'] ?? 'No vehicle details were returned.'),
                'vehicle' => null,
            ]);
        }

        $year = (int) ($vehicle['year'] ?? 0);
        $limit = $this->maximumVehicleAge();

        if ($year > 0 && ((int) date('Y') - $year) > $limit) {
            return response()->json([
                'labelled_mock' => false,
                'called' => true,
                'message' => 'The vehicle cannot be more than '.$limit.' years old.',
                'vehicle' => null,
            ]);
        }

        $vehicle['registration'] = strtoupper(str_replace(' ', '', $data['registration']));

        return response()->json([
            'labelled_mock' => false,
            'called' => true,
            'message' => 'Vehicle details were returned. Confirm this is the right vehicle.',
            'vehicle' => $vehicle,
        ]);
    }

    public function licensing(NvtClient $nvt): JsonResponse
    {
        return $this->list($nvt->licensingAuthorities(), 'Mock licensing list. NVT is disabled, so no authorities were retrieved.');
    }

    public function enumeration(string $type, NvtClient $nvt): JsonResponse
    {
        return $this->list($nvt->enumeration($type), 'Mock enumeration. NVT is disabled, so no coded list was retrieved.');
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function list(array $result, string $mockMessage): JsonResponse
    {
        if (! (bool) config('integrations.providers.nvt.enabled', false)) {
            return response()->json([
                'labelled_mock' => true,
                'called' => false,
                'message' => $mockMessage,
                'options' => [],
            ]);
        }

        return response()->json([
            'labelled_mock' => false,
            'called' => (bool) ($result['called'] ?? false),
            'message' => (string) ($result['message'] ?? 'The list was returned.'),
            'options' => $result['enumerations'] ?? [],
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $vehicle
     */
    private function hasVehicleDetail(?array $vehicle): bool
    {
        if ($vehicle === null) {
            return false;
        }

        foreach (['make', 'model', 'year', 'engine_size', 'fuel', 'transmission', 'abi_code', 'colour', 'wheel_plan'] as $field) {
            $value = $vehicle[$field] ?? null;

            if (! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }

            if ($field === 'abi_code' && preg_match('/^0+$/', (string) $value) === 1) {
                continue;
            }

            return true;
        }

        return false;
    }

    private function maximumVehicleAge(): int
    {
        foreach (config('quote.products.taxi.steps.vehicle.fields', []) as $field) {
            if (is_array($field) && ($field['name'] ?? null) === 'year' && isset($field['max_vehicle_age'])) {
                return (int) $field['max_vehicle_age'];
            }
        }

        return 30;
    }
}
