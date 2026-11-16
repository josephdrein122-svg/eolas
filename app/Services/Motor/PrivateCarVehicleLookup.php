<?php

namespace App\Services\Motor;

use App\Integrations\Nvt\NvtClient;
use App\Models\Brand;
use App\Models\Quotation;
use App\Models\User;
use App\Services\ActivityRecorder;

/**
 * NVT supplies Private Car registration details. The active vehicle provider
 * decides whether Open GI identification follows. This does not rate the risk.
 */
class PrivateCarVehicleLookup
{
    public function __construct(
        private ActivityRecorder $activity,
        private NvtClient $nvt,
        private OpenGiVehicleDiscovery $discovery,
        private OpenGiVehicleSelection $selection,
        private PrivateCarProvider $providers,
        private MotorListOptions $lists,
        private MotorRiskCatalogue $catalogue,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function registration(string $registration, ?Brand $brand = null): array
    {
        $result = $this->nvt->vehicleLookup($registration);

        if (($result['called'] ?? false) !== true) {
            return [
                'called' => false,
                'nvt' => false,
                'saved' => false,
                'message' => (string) ($result['message'] ?? 'NVT was not called. Enter the vehicle details yourself.'),
                'vehicle' => null,
            ];
        }

        $vehicle = $this->details(is_array($result['vehicle'] ?? null) ? $result['vehicle'] : [], $registration);

        if ($vehicle === null) {
            return [
                'called' => true,
                'nvt' => true,
                'saved' => false,
                'message' => 'NVT did not return vehicle details. Enter the vehicle yourself. No ABI code was created.',
                'vehicle' => null,
            ];
        }

        return [
            'called' => true,
            'nvt' => true,
            'saved' => false,
            'message' => $this->providers->usesNvtVehicle($brand)
                ? ($vehicle['nvt_abi_code'] !== null
                    ? 'We found this vehicle. Confirm it if the details are right.'
                    : 'We found this vehicle. Confirm it if the details are right. The insurer vehicle code was not returned.')
                : 'We found this vehicle. Confirm it if the details are right.',
            'vehicle' => $vehicle,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function search(Quotation $quotation, User $user, string $registration): array
    {
        abort_unless($quotation->product?->code === 'private_car', 404);
        $found = $this->registration($registration, $quotation->brand);

        if ($found['vehicle'] === null) {
            return $found;
        }

        $vehicle = $found['vehicle'];
        $this->store($quotation, $vehicle);

        if ($this->providers->usesNvtVehicle($quotation->brand)) {
            $abi = is_string($vehicle['nvt_abi_code'] ?? null) ? $vehicle['nvt_abi_code'] : '';
            $this->activity->record($quotation, 'motor_vehicle.searched', 'NVT returned the vehicle details.', $quotation->customer_id, [
                'nvt_called' => true,
                'nvt_abi' => $abi !== '' ? $abi : null,
                'open_gi_called' => false,
                'quote_called' => false,
            ]);

            return [
                'called' => true,
                'nvt' => true,
                'saved' => true,
                'confirmed' => false,
                'message' => $abi !== ''
                    ? 'NVT returned the vehicle details. ABI '.$abi.' is stored from NVT. Confirm the vehicle before requesting a price.'
                    : 'NVT returned the vehicle details and did not return an ABI code. Confirm the vehicle before requesting a price.',
                'vehicle' => $vehicle,
                'nvt_abi' => $abi !== '' ? $abi : null,
            ];
        }

        $quotation->unsetRelation('latestVersion');
        $quotation->load('latestVersion');
        $identification = $this->discovery->identify($quotation, $user);
        $storedMake = trim((string) ($quotation->fresh()->latestVersion?->proposal_data['motor_risk']['values']['make'] ?? ''));
        $makeMessage = null;

        if ($storedMake === '') {
            $makeMessage = trim((string) ($vehicle['make'] ?? '')) === ''
                ? 'The lookup did not return a manufacturer. Enter the make before confirming this vehicle.'
                : 'The manufacturer was not matched to the insurer list. Choose the make before confirming this vehicle.';
        }
        $stored = $quotation->fresh()->latestVersion?->proposal_data['open_gi_vehicle'] ?? null;
        $abi = is_array($stored) ? (string) ($stored['abi_code'] ?? '') : '';
        $this->activity->record($quotation, 'motor_vehicle.searched', 'NVT returned registration details and Open GI identification followed. No rating request was sent.', $quotation->customer_id, [
            'nvt_called' => true,
            'open_gi_abi' => $abi !== '' ? $abi : null,
            'quote_called' => false,
        ]);

        return [
            'called' => true,
            'nvt' => true,
            'saved' => true,
            'message' => $makeMessage ?? $this->identifiedMessage($identification, $abi),
            'vehicle' => $vehicle,
            'open_gi_abi' => $abi !== '' ? $abi : null,
        ];
    }

    private function identifiedMessage(string $identification, string $abi): string
    {
        if ($abi !== '' && str_contains($identification, 'matched this vehicle')) {
            return 'Vehicle specification matched.';
        }

        if (str_contains($identification, 'Several') || str_contains($identification, 'Choose')) {
            return 'Vehicle identified. Choose the matching specification.';
        }

        return 'Vehicle identified. No specification matched yet. Choose the model family.';
    }

    /**
     * @param  array<string, mixed>  $vehicle
     */
    private function store(Quotation $quotation, array $vehicle): void
    {
        $version = $quotation->latestVersion;
        abort_if($version === null, 404);
        $proposal = is_array($version->proposal_data) ? $version->proposal_data : [];
        $risk = is_array($proposal['motor_risk'] ?? null) ? $proposal['motor_risk'] : [];
        $values = is_array($risk['values'] ?? null) ? $risk['values'] : [];
        $selections = is_array($risk['selections'] ?? null) ? $risk['selections'] : [];
        $values['registration'] = $vehicle['registration'];
        $values['make'] = $vehicle['make'];
        $values['model'] = $vehicle['model'];
        $values['year'] = $vehicle['year'];
        $values['engine_size'] = $vehicle['engine_size'];
        $values['vehicle_entry'] = 'lookup';
        $values['vehicle_details_source'] = '';
        $values['vehicle_lookup_snapshot'] = json_encode([
            'source' => 'nvt',
            'registration' => $vehicle['registration'],
            'make' => $vehicle['make'],
            'model' => $vehicle['model'],
            'year' => $vehicle['year'],
            'engine_size' => $vehicle['engine_size'],
            'fuel' => $vehicle['fuel'],
            'transmission' => $vehicle['transmission'],
            'colour' => $vehicle['colour'],
            'body' => $vehicle['body'],
            'doors' => $vehicle['doors'],
            'seats' => $vehicle['seats'],
            'imported' => $vehicle['imported'],
            'left_hand_drive' => $vehicle['left_hand_drive'],
            'vehicle_class' => $vehicle['vehicle_class'],
            'nvt_abi_code' => $vehicle['nvt_abi_code'],
        ]);
        $values['seats'] = $vehicle['seats'] ?? '';
        $values['model'] = $vehicle['model'] ?? '';
        $values['year'] = $vehicle['year'] ?? '';
        $values['engine_size'] = $vehicle['engine_size'] ?? '';

        if ($this->providers->usesNvtVehicle($quotation->brand)) {
            $fuel = strtolower((string) ($vehicle['fuel'] ?? ''));

            foreach (['petrol', 'diesel', 'hybrid', 'electric'] as $option) {
                if ($fuel === $option || str_contains($fuel, $option)) {
                    $values['fuel'] = $option;
                    unset($selections['fuel']);
                    break;
                }
            }
        } else {
            $this->assignListedVehicleValue($quotation, $values, $selections, 'make', $vehicle['make'] ?? null);
            $this->assignListedVehicleValue($quotation, $values, $selections, 'fuel', $vehicle['fuel'] ?? null);
            $this->assignListedVehicleValue($quotation, $values, $selections, 'transmission', $vehicle['transmission'] ?? null);
        }

        $proposal['motor_risk'] = [
            ...$risk,
            'values' => $values,
            'selections' => $selections,
        ];
        $proposal = $this->selection->invalidate($proposal, $values);
        unset($proposal['open_gi_vehicle']);

        if ($version->options()->exists()) {
            $proposal['insurer_results_stale'] = true;
        }

        if ($this->providers->usesNvtVehicle($quotation->brand)) {
            $proposal['nvt_vehicle'] = [
                'provider' => 'nvt',
                'operation' => 'vehicle_lookup',
                'source' => 'nvt',
                'abi_code' => $vehicle['nvt_abi_code'],
                'make' => $vehicle['make'],
                'model' => $vehicle['model'],
                'year' => $vehicle['year'],
                'engine_size' => $vehicle['engine_size'],
                'fuel' => $vehicle['fuel'],
                'transmission' => $vehicle['transmission'],
                'body' => $vehicle['body'],
                'doors' => $vehicle['doors'],
                'seats' => $vehicle['seats'],
                'imported' => $vehicle['imported'],
                'left_hand_drive' => $vehicle['left_hand_drive'],
                'vehicle_class' => $vehicle['vehicle_class'],
                'colour' => $vehicle['colour'],
            ];
        }

        $version->proposal_data = $proposal;
        $version->save();
    }

    /**
     * @param  array<string, mixed>  $vehicle
     * @return array<string, ?string>|null
     */
    private function details(array $vehicle, string $registration): ?array
    {
        if (($vehicle['status'] ?? null) !== 'Success' || (trim((string) ($vehicle['make'] ?? '')) === '' && trim((string) ($vehicle['model'] ?? '')) === '')) {
            return null;
        }

        $nvtAbi = trim((string) ($vehicle['abi_code'] ?? ''));

        return [
            'registration' => strtoupper(str_replace(' ', '', $registration)),
            'make' => $this->text($vehicle['make'] ?? null),
            'model' => $this->text($vehicle['model'] ?? null),
            'year' => $this->text($vehicle['year'] ?? null),
            'engine_size' => $this->text($vehicle['engine_size'] ?? null),
            'fuel' => $this->text($vehicle['fuel'] ?? null),
            'transmission' => $this->text($vehicle['transmission'] ?? null),
            'colour' => $this->text($vehicle['colour'] ?? null),
            'body' => $this->text($vehicle['body'] ?? null),
            'doors' => $this->text($vehicle['doors'] ?? null),
            'seats' => $this->text($vehicle['seats'] ?? null),
            'imported' => $this->text($vehicle['imported'] ?? null),
            'left_hand_drive' => $this->text($vehicle['left_hand_drive'] ?? null),
            'vehicle_class' => $this->text($vehicle['vehicle_class'] ?? null),
            'nvt_abi_code' => $nvtAbi !== '' ? $nvtAbi : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $selections
     */
    private function assignListedVehicleValue(Quotation $quotation, array &$values, array &$selections, string $name, mixed $raw): void
    {
        $text = trim((string) $raw);

        if ($text === '' || ! $quotation->brand instanceof Brand) {
            $values[$name] = '';
            unset($selections[$name]);

            return;
        }

        $field = collect($this->catalogue->fields('private_car'))->firstWhere('name', $name);
        $applied = is_array($field) ? $this->lists->apply($quotation->brand, $field) : [];
        $options = is_array($applied['options'] ?? null) ? $applied['options'] : [];
        $needle = $this->compact($text);
        $matches = [];
        $prefixMatches = [];

        foreach ($options as $code => $label) {
            $codeKey = $this->compact((string) $code);
            $labelKey = $this->compact((string) $label);

            if ($codeKey === $needle || $labelKey === $needle) {
                $matches[] = (string) $code;
            } elseif ($name === 'make' && strlen($needle) >= 4 && $labelKey !== '' && str_starts_with($labelKey, $needle)) {
                $prefixMatches[] = (string) $code;
            }
        }

        if ($matches === [] && count($prefixMatches) === 1) {
            $matches = $prefixMatches;
        }

        if (count($matches) === 1) {
            $values[$name] = $matches[0];

            if (($applied['verified_list'] ?? false) === true) {
                $selected = $this->lists->selections($quotation->brand, [$name => $matches[0]]);

                if (isset($selected[$name]) && is_array($selected[$name])) {
                    $selections[$name] = $selected[$name];

                    return;
                }
            }

            unset($selections[$name]);

            return;
        }

        if ($options !== [] || $name !== 'make') {
            $values[$name] = '';
            unset($selections[$name]);

            return;
        }

        $values[$name] = $text;
        $selections['make'] = [
            'code' => $text,
            'label' => $text,
            'vt_code' => '',
            'vt_description' => $text,
        ];
    }

    private function compact(string $value): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', $value));
    }

    private function text(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
