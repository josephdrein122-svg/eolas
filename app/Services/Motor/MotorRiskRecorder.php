<?php

namespace App\Services\Motor;

use App\Models\Brand;
use App\Models\Quotation;
use App\Models\QuoteVersion;
use App\Services\ActivityRecorder;

class MotorRiskRecorder
{
    public function __construct(
        private MotorRiskCatalogue $catalogue,
        private MotorListOptions $lists,
        private OpenGiVehicleSelection $vehicles,
        private PrivateCarProvider $providers,
        private ActivityRecorder $activity,
    ) {}

    /**
     * @param  array<string, mixed>  $values
     * @param  list<array<string, mixed>>  $drivers
     */
    public function save(Quotation $quotation, array $values, array $drivers, ?string $driverChoice = null, bool $removeDrivers = false): Quotation
    {
        abort_unless($quotation->product?->code === 'private_car', 404);

        $version = $quotation->latestVersion;
        abort_if($version === null, 404);
        $proposal = $version->proposal_data ?? [];
        $quotation->loadMissing('brand');
        $previous = is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [];
        $previousSelections = is_array($proposal['motor_risk']['selections'] ?? null) ? $proposal['motor_risk']['selections'] : [];
        $stored = [];
        $catalogueFields = $this->catalogue->fields('private_car');
        $changed = [];

        foreach ($catalogueFields as $field) {
            $name = $field['name'];
            $value = $values[$name] ?? null;
            $value = is_string($value) ? trim($value) : $value;
            $prior = $previous[$name] ?? null;
            $prior = is_string($prior) ? trim($prior) : $prior;

            if (array_key_exists($name, $previous) && $value === $prior) {
                $stored[$name] = $value;

                continue;
            }

            $changed[] = $field;
        }

        if ($quotation->brand instanceof Brand && $changed !== []) {
            $this->lists->preload($quotation->brand, array_values(array_filter(
                $changed,
                fn (array $field): bool => ($field['requires_provider_field'] ?? false) === true,
            )));
        }

        foreach ($changed as $field) {
            $name = $field['name'];

            if (($field['requires_provider_field'] ?? false) === true && $quotation->brand instanceof Brand) {
                $applied = $this->lists->apply($quotation->brand, $field);

                if (($applied['field_list'] ?? false) !== true && ($applied['verified_list'] ?? false) !== true) {
                    $stored[$name] = $previous[$name] ?? null;

                    continue;
                }
            }

            $value = $values[$name] ?? null;
            $stored[$name] = is_string($value) ? trim($value) : $value;
        }

        $previousDrivers = MotorRiskProfile::fromProposal('private_car', $proposal)->additionalDrivers;
        $previousChoice = $proposal['motor_risk']['additional_driver_choice'] ?? null;
        $choice = in_array($driverChoice, ['yes', 'no'], true)
            ? $driverChoice
            : (is_string($previousChoice) && in_array($previousChoice, ['yes', 'no'], true) ? $previousChoice : null);

        if ($driverChoice === 'no' && ! $removeDrivers) {
            $drivers = $previousDrivers;
        } elseif ($driverChoice === 'no' && $removeDrivers) {
            $drivers = [];
        }

        $additional = $this->additionalDrivers($drivers);

        if ($quotation->brand instanceof Brand) {
            $stored = $this->lists->keepStored($quotation->brand, $previous, $stored);
        }

        $proposal['motor_risk'] = [
            'product' => 'private_car',
            'values' => $stored,
            'selections' => $quotation->brand instanceof Brand ? $this->lists->selections($quotation->brand, $stored, $previousSelections) : [],
            'additional_drivers' => $additional,
            'additional_driver_choice' => $choice,
            'nvt_product' => null,
        ];
        $proposal = $this->vehicles->invalidate($proposal, $stored);
        $proposal = $this->invalidateUnconfirmedVehicle($proposal, $stored, $version);
        $proposal['rating_provider'] = $this->providers->rating($quotation->brand);
        $proposal['vehicle_provider'] = $this->providers->vehicle($quotation->brand);
        $version->proposal_data = $proposal;
        $version->save();

        $this->activity->record($quotation, 'motor_risk.saved', 'Private Car risk details saved. No insurer was contacted.', $quotation->customer_id, [
            'product' => 'private_car',
            'nvt_called' => false,
        ]);

        return $quotation->refresh();
    }

    /**
     * A lookup stays unconfirmed until the agent accepts it. A changed
     * registration drops the previous NVT identity so it cannot be rated.
     *
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    private function invalidateUnconfirmedVehicle(array $proposal, array $stored, QuoteVersion $version): array
    {
        $registration = strtoupper(str_replace(' ', '', (string) ($stored['registration'] ?? '')));
        $snapshot = json_decode((string) ($stored['vehicle_lookup_snapshot'] ?? ''), true);
        $snapshotRegistration = is_array($snapshot)
            ? strtoupper(str_replace(' ', '', (string) ($snapshot['registration'] ?? '')))
            : '';
        $confirmed = ($stored['vehicle_details_source'] ?? '') === 'lookup'
            && ($snapshotRegistration === '' || $snapshotRegistration === $registration);

        if ($confirmed || ! is_array($proposal['nvt_vehicle'] ?? null)) {
            return $proposal;
        }

        unset($proposal['nvt_vehicle']);

        if ($version->options()->exists()) {
            $proposal['insurer_results_stale'] = true;
        }

        return $proposal;
    }

    /**
     * Person maxOccurs is 5, including the proposer, so four additional drivers are stored.
     *
     * @param  list<array<string, mixed>>  $drivers
     * @return list<array{first_name: string, surname: string, name: string, date_of_birth: string}>
     */
    private function additionalDrivers(array $drivers): array
    {
        $additional = [];

        foreach (array_slice($drivers, 0, 4) as $driver) {
            if (! is_array($driver)) {
                continue;
            }

            $first = trim((string) ($driver['first_name'] ?? ''));
            $surname = trim((string) ($driver['surname'] ?? ''));
            $legacy = trim((string) ($driver['name'] ?? ''));
            $date = trim((string) ($driver['date_of_birth'] ?? ''));

            if ($first === '' && $surname === '' && $legacy === '' && $date === '') {
                continue;
            }

            $additional[] = [
                'first_name' => $first,
                'surname' => $surname,
                'name' => $first !== '' || $surname !== '' ? trim($first.' '.$surname) : $legacy,
                'date_of_birth' => $date,
            ];
        }

        return $additional;
    }
}
