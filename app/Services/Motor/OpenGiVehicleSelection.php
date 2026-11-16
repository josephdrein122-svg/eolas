<?php

namespace App\Services\Motor;

use App\Models\Quotation;
use App\Models\User;
use App\Services\ActivityRecorder;
use Illuminate\Validation\ValidationException;

/**
 * Confirmed Open GI vehicle specifications for a quotation version.
 * Specifications come from stored getVehicleSpecs responses.
 * A body style is stored only after an agent confirms it.
 */
class OpenGiVehicleSelection
{
    public function __construct(
        private ActivityRecorder $activity,
        private OpenGiVehicleCatalogue $catalogue,
    ) {}

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $selections
     * @return list<array<string, mixed>>
     */
    public function candidates(array $values, array $selections = [], ?array $rows = null): array
    {
        $snapshot = $this->snapshot($values);
        $matched = $rows === null
            ? $this->catalogue->matching($values, $selections, $snapshot)
            : $this->catalogue->partitionRows($rows, $values, $selections, $snapshot)['compatible'];

        return $this->described($matched, $this->registrationAbi($values));
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $selections
     * @param  list<array<string, mixed>>|null  $rows
     * @return list<array<string, mixed>>
     */
    public function conflicts(array $values, array $selections = [], ?array $rows = null): array
    {
        $snapshot = $this->snapshot($values);
        $matched = $rows === null
            ? $this->catalogue->conflicting($values, $selections, $snapshot)
            : $this->catalogue->partitionRows($rows, $values, $selections, $snapshot)['conflicts'];

        return $this->described($matched, $this->registrationAbi($values));
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    public function confirmationConflicts(array $proposal, array $values): array
    {
        $confirmed = $this->confirmedForRating($proposal, $values);

        if ($confirmed === null) {
            return [];
        }

        return $this->catalogue->lookupConflict($confirmed, $this->snapshot($values));
    }

    /**
     * @param  list<array<string, mixed>>  $specifications
     * @return list<array<string, mixed>>
     */
    private function described(array $specifications, ?string $reference): array
    {
        return array_map(function (array $specification) use ($reference): array {
            $specification['registration_reference'] = $reference !== null && $reference === $specification['abi_code'];

            return $specification;
        }, $specifications);
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>|null
     */
    public function confirmedForRating(array $proposal, array $values): ?array
    {
        $stored = $proposal['open_gi_vehicle'] ?? null;

        if (! is_array($stored) || ($stored['fingerprint'] ?? '') !== $this->fingerprint($values)) {
            return null;
        }

        $provider = $stored['provider'] ?? null;
        $operation = $stored['operation'] ?? null;

        if (($provider !== null && $provider !== 'open_gi') || ($operation !== null && $operation !== 'getVehicleSpecs')) {
            return null;
        }

        $specification = $this->specification((string) ($stored['identifier'] ?? ''), $proposal);

        if ($specification === null || ($stored['abi_code'] ?? '') !== $specification['abi_code']) {
            return null;
        }

        return $specification;
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $selections
     * @return array{state: string, candidates: list<array<string, mixed>>, confirmed: ?array<string, mixed>, registration_abi: ?string}
     */
    public function present(array $proposal, array $values, array $selections = []): array
    {
        $rows = $this->lookupRows($proposal);
        $candidates = $this->candidates($values, $selections, $rows);
        $conflicts = $this->conflicts($values, $selections, $rows);
        $blocking = [];

        foreach ($conflicts as $conflict) {
            if ($this->abiOnly($conflict)) {
                $candidates[] = $conflict;
            } else {
                $blocking[] = $conflict;
            }
        }

        $conflicts = $blocking;
        $confirmed = $this->confirmedForRating($proposal, $values);
        $stored = is_array($proposal['open_gi_vehicle'] ?? null) ? $proposal['open_gi_vehicle'] : null;
        $agent = $confirmed !== null && is_string($stored['confirmed_by'] ?? null)
            ? User::query()->find($stored['confirmed_by'])
            : null;

        return [
            'state' => $this->state($values, $candidates, $confirmed, $conflicts),
            'candidates' => $candidates,
            'conflicts' => $conflicts,
            'confirmed' => $confirmed === null || $stored === null ? null : [
                ...$confirmed,
                'confirmation_method' => ($stored['confirmation_method'] ?? '') === 'automatic' ? 'automatic' : 'agent',
                'confirmed_at' => $stored['confirmed_at'] ?? null,
                'confirmed_by_name' => $agent?->name,
            ],
            'registration_abi' => $this->registrationAbi($values),
            'lookup' => $this->lookupSummary($proposal, $confirmed, $candidates),
        ];
    }

    public function confirm(Quotation $quotation, User $user, string $identifier, string $method = 'agent', bool $acceptConflict = false): void
    {
        abort_unless($quotation->product?->code === 'private_car', 404);
        $version = $quotation->latestVersion;
        abort_if($version === null, 404);
        $proposal = $version->proposal_data ?? [];
        $values = is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [];
        $selections = is_array($proposal['motor_risk']['selections'] ?? null) ? $proposal['motor_risk']['selections'] : [];
        $chosen = null;

        $rows = $this->lookupRows($proposal);

        foreach ([...$this->candidates($values, $selections, $rows), ...$this->conflicts($values, $selections, $rows)] as $candidate) {
            if ($candidate['identifier'] === $identifier) {
                $chosen = $candidate;
            }
        }

        if ($chosen === null) {
            throw ValidationException::withMessages([
                'identifier' => 'Choose one of the Open GI specifications for this vehicle.',
            ]);
        }

        $conflicts = is_array($chosen['lookup_conflicts'] ?? null) ? $chosen['lookup_conflicts'] : [];
        $blocking = array_values(array_filter(
            $conflicts,
            fn (mixed $reason): bool => ! str_contains((string) $reason, 'ABI'),
        ));

        if ($blocking !== [] && ! $acceptConflict) {
            throw ValidationException::withMessages([
                'identifier' => 'This specification does not match the registration lookup. '.implode(' ', $conflicts).' Tick the correction only if the registration details themselves are wrong.',
            ]);
        }

        $snapshot = json_decode((string) ($values['vehicle_lookup_snapshot'] ?? ''), true);
        $seats = is_array($snapshot) ? trim((string) ($snapshot['seats'] ?? '')) : '';

        if (trim((string) ($values['seats'] ?? '')) === '' && preg_match('/^[1-9]$/', $seats) === 1) {
            $values['seats'] = $seats;
            $proposal['motor_risk']['values'] = $values;
        }

        $proposal['open_gi_vehicle'] = [
            'provider' => 'open_gi',
            'operation' => 'getVehicleSpecs',
            'abi_code' => $chosen['abi_code'],
            'identifier' => $chosen['identifier'],
            'make' => $chosen['make'],
            'model_family' => $chosen['model_family'],
            'description' => $chosen['description'],
            'confirmation_method' => $method === 'automatic' ? 'automatic' : 'agent',
            'confirmed_at' => now()->toIso8601String(),
            'confirmed_by' => $user->id,
            'version_id' => $version->id,
            'fingerprint' => $this->fingerprint($values),
            'lookup_at' => is_array($proposal['open_gi_lookup'] ?? null) ? ($proposal['open_gi_lookup']['retrieved_at'] ?? null) : null,
            'registration_abi_match' => $this->registrationAbi($values) !== null && $this->registrationAbi($values) === (string) $chosen['abi_code'],
        ];
        $version->proposal_data = $proposal;
        $version->save();

        $this->activity->record($quotation, 'motor_vehicle.confirmed', 'An Open GI vehicle specification was confirmed for this quotation version. No rating request was sent.', $quotation->customer_id, [
            'version_id' => $version->id,
            'identifier' => $chosen['identifier'],
            'abi_code' => $chosen['abi_code'],
            'called' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function invalidate(array $proposal, array $values): array
    {
        $stored = $proposal['open_gi_vehicle'] ?? null;

        if (is_array($stored) && ($stored['fingerprint'] ?? '') !== $this->fingerprint($values)) {
            unset($proposal['open_gi_vehicle']);
        }

        return $proposal;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function specification(string $identifier, ?array $proposal = null): ?array
    {
        if ($identifier === '') {
            return null;
        }

        foreach ($this->lookupRows($proposal ?? []) ?? [] as $row) {
            if (($row['identifier'] ?? '') === $identifier) {
                return $row;
            }
        }

        if (is_array($proposal) && array_key_exists('open_gi_lookup', $proposal)) {
            return null;
        }

        return $this->catalogue->find($identifier);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function fingerprint(array $values): string
    {
        $snapshot = $this->snapshot($values);

        return implode('|', [
            $this->text($values['registration'] ?? null),
            $this->text($values['make'] ?? null),
            $this->text($values['model'] ?? null),
            preg_replace('/\D/', '', (string) ($values['year'] ?? '')) ?? '',
            preg_replace('/\D/', '', (string) ($values['engine_size'] ?? '')) ?? '',
            $this->text($values['fuel'] ?? null),
            $this->text($snapshot['transmission'] ?? null),
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<array<string, mixed>>  $candidates
     * @param  array<string, mixed>|null  $confirmed
     */
    private function state(array $values, array $candidates, ?array $confirmed, array $conflicts = []): string
    {
        if ($confirmed !== null) {
            return 'verified';
        }

        if ($candidates !== [] || $conflicts !== []) {
            return ($values['vehicle_details_source'] ?? '') === 'lookup' ? 'specification_required' : 'found';
        }

        $snapshot = $this->snapshot($values);
        $identified = trim((string) ($snapshot['make'] ?? '')) !== ''
            || trim((string) ($snapshot['model'] ?? '')) !== ''
            || trim((string) ($values['make'] ?? '')) !== ''
            || trim((string) ($values['model'] ?? '')) !== '';

        return $identified ? 'catalogue_unavailable' : 'not_looked_up';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function registrationAbi(array $values): ?string
    {
        $code = trim((string) ($this->snapshot($values)['nvt_abi_code'] ?? ''));

        return $code === '' ? null : $code;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function snapshot(array $values): array
    {
        $decoded = json_decode((string) ($values['vehicle_lookup_snapshot'] ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function text(mixed $value): string
    {
        $text = trim((string) $value);
        $collapsed = preg_replace('/\s+/', ' ', $text) ?? $text;

        return strtoupper($collapsed);
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return list<array<string, mixed>>|null
     */
    private function lookupRows(array $proposal): ?array
    {
        $lookup = $proposal['open_gi_lookup'] ?? null;

        if (! is_array($lookup) || ! is_array($lookup['specifications'] ?? null)) {
            return null;
        }

        return array_values(array_filter($lookup['specifications'], is_array(...)));
    }

    /**
     * @param  array<string, mixed>  $specification
     */
    private function abiOnly(array $specification): bool
    {
        $reasons = is_array($specification['lookup_conflicts'] ?? null) ? $specification['lookup_conflicts'] : [];

        if ($reasons === []) {
            return false;
        }

        foreach ($reasons as $reason) {
            if (! str_contains((string) $reason, 'ABI')) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>|null  $confirmed
     * @param  list<array<string, mixed>>  $candidates
     * @return array<string, mixed>|null
     */
    private function lookupSummary(array $proposal, ?array $confirmed, array $candidates): ?array
    {
        $lookup = $proposal['open_gi_lookup'] ?? null;

        if (! is_array($lookup)) {
            return null;
        }

        $selected = is_array($confirmed) ? trim((string) ($confirmed['abi_code'] ?? '')) : '';
        $alternatives = [];

        foreach ($candidates as $candidate) {
            $abi = trim((string) ($candidate['abi_code'] ?? ''));

            if ($abi !== '' && $abi !== $selected) {
                $alternatives[$abi] = $abi;
            }
        }

        $stored = is_array($proposal['open_gi_vehicle'] ?? null) ? $proposal['open_gi_vehicle'] : [];

        return [
            'fresh' => ($lookup['fresh'] ?? false) === true,
            'retrieved_at' => $lookup['retrieved_at'] ?? null,
            'make' => $lookup['make'] ?? null,
            'families' => is_array($lookup['families'] ?? null) ? array_values($lookup['families']) : [],
            'returned' => (int) ($lookup['returned'] ?? 0),
            'identifier' => $stored['identifier'] ?? null,
            'abi_code' => $selected !== '' ? $selected : ($stored['abi_code'] ?? null),
            'alternative_abis' => array_values($alternatives),
            'registration_verified' => ($stored['registration_abi_match'] ?? false) === true,
        ];
    }
}
