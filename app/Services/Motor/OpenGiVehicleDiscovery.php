<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesClient;
use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\HostedQuotes\HostedQuotesException;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Integrations\HostedQuotes\HostedQuotesSingleUsePermit;
use App\Integrations\HostedQuotes\HostedQuotesVehicleResponse;
use App\Models\IntegrationAuditEvent;
use App\Models\Quotation;
use App\Models\User;
use App\Services\ActivityRecorder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Maps a saved vehicle to Open GI's manufacturer name and retrieves one catalogue page per explicit action.
 * Stored responses are reused. No ABI code is invented and no rating request is sent.
 */
class OpenGiVehicleDiscovery
{
    public function __construct(
        private ActivityRecorder $activity,
        private HostedQuotesClient $client,
        private HostedQuotesEnumerationService $enumerations,
        private HostedQuotesSettings $settings,
        private HostedQuotesSingleUsePermit $permit,
        private HostedQuotesVehicleResponse $responses,
        private OpenGiVehicleCatalogue $catalogue,
        private OpenGiVehicleSelection $selection,
    ) {}

    /**
     * @return array{
     *     make: ?string,
     *     message: string,
     *     families: list<array{name: string, specifications_stored: bool}>,
     *     can_retrieve_models: bool,
     *     can_retrieve: bool
     * }
     */
    public function present(Quotation $quotation, ?User $user = null): array
    {
        $make = $this->make($quotation);
        $proposal = is_array($quotation->latestVersion?->proposal_data) ? $quotation->latestVersion->proposal_data : [];
        $lookup = is_array($proposal['open_gi_lookup'] ?? null) ? $proposal['open_gi_lookup'] : [];
        $freshNames = is_array($lookup['model_names'] ?? null) ? array_values(array_filter($lookup['model_names'], is_string(...))) : [];
        $families = $make === null ? [] : $this->matchingFamilies($quotation, $make);
        $canRetrieve = $this->canRetrieve($quotation, $user) && $make !== null;
        $stored = array_filter($families, fn (array $family): bool => $family['specifications_stored']);

        return [
            'make' => $make,
            'message' => $freshNames !== []
                ? 'The latest registration search requested '.$make.' specifications from Open GI. Stored specification lists were not used as the result.'
                : $this->message($make, $families, $stored),
            'families' => $families,
            'manual_families' => $freshNames !== [] ? $freshNames : ($make === null ? [] : $this->families($make)),
            'can_retrieve_models' => $canRetrieve && $freshNames === [] && $make !== null && $this->families($make) === [] && $user instanceof User && $user->hasPermission('integrations.uat-rate'),
            'can_retrieve' => $canRetrieve,
        ];
    }

    public function retrieveModels(Quotation $quotation, User $user): string
    {
        $this->guard($quotation, $user);
        $make = $this->make($quotation);

        if ($make === null) {
            return 'Open GI has no single manufacturer name for this vehicle. No catalogue request was sent.';
        }

        if ($this->families($make) !== []) {
            return 'Open GI model families for '.$make.' are already stored. No further request was sent.';
        }

        return $this->call($quotation, $user, 'getVehicleModels', $make, null);
    }

    public function retrieveSpecifications(Quotation $quotation, User $user, string $model): string
    {
        abort_unless($quotation->product?->code === 'private_car', 404);
        abort_unless($user->hasPermission('quotes.create'), 403);
        abort_unless($this->settings->lookupsAuthorised() || $this->settings->uatDiagnosticRatingEnabled(), 403);
        abort_unless($this->settings->addressesMatch(), 403);
        $make = $this->make($quotation);
        $model = trim($model);

        if ($make === null || $model === '') {
            return 'Choose a stored Open GI model family. No catalogue request was sent.';
        }

        $known = $this->families($make);

        if (! in_array($model, $known, true)) {
            return 'That model family was not returned by Open GI for '.$make.'. No catalogue request was sent.';
        }

        if ($this->specificationsStored($make, $model)) {
            return 'Open GI specifications for '.$make.' '.$model.' are already stored. No further request was sent.';
        }

        return $this->call($quotation, $user, 'getVehicleSpecs', $make, $model);
    }

    /**
     * Requests the matching model family from Open GI for this registration search.
     * Stored specification lists are not used as the result. A registration is not
     * sent to Open GI, and getQuote is not called. Open GI has no registration-to-ABI operation.
     */
    public function identify(Quotation $quotation, User $user): string
    {
        abort_unless($quotation->product?->code === 'private_car', 404);
        abort_unless($user->hasPermission('quotes.create'), 403);

        if ((! $this->settings->lookupsAuthorised() && ! $this->settings->uatDiagnosticRatingEnabled()) || ! $this->settings->addressesMatch()) {
            return 'Open GI vehicle identification is closed. The vehicle details can be saved. No request was sent.';
        }

        $lock = Cache::lock('open-gi-identify-'.$quotation->id, 60);

        if (! $lock->get()) {
            return 'Vehicle identification is already in progress. No further request was sent.';
        }

        try {
            $make = $this->make($quotation);

            if ($make === null) {
                $this->rememberLookup($quotation, $make, [], [], false, 'Open GI has no matching manufacturer for these vehicle details.');

                return 'Open GI has no matching manufacturer for these vehicle details. The details are kept and no ABI code was marked verified.';
            }

            $models = $this->fetch($quotation, $user, 'getVehicleModels', $make, null);

            if ($models['ok'] !== true) {
                $this->rememberLookup($quotation, $make, [], [], false, $models['message']);

                return $models['message'];
            }

            $names = [];

            foreach (is_array($models['parsed']['models'] ?? null) ? $models['parsed']['models'] : [] as $model) {
                $name = trim((string) (is_array($model) ? ($model['name'] ?? '') : ''));

                if ($name !== '') {
                    $names[] = $name;
                }
            }

            $values = $this->values($quotation);
            $modelName = trim((string) ($values['values']['model'] ?? ''));

            if ($modelName === '') {
                $modelName = trim((string) ($values['snapshot']['model'] ?? ''));
            }

            $families = $this->catalogue->relevantFamilies($names, $modelName);

            if ($families === []) {
                $this->rememberLookup($quotation, $make, [], [], true, 'No Open GI model family matched this vehicle.', $names);

                return 'Open GI returned the '.$make.' model families. None match this vehicle. Choose the model family. No rating request was sent.';
            }

            $rows = [];
            $failure = null;

            foreach ($families as $family) {
                $specs = $this->fetch($quotation, $user, 'getVehicleSpecs', $make, $family);

                if ($specs['ok'] !== true) {
                    $failure = $specs['message'];

                    continue;
                }

                foreach ($this->catalogue->rowsFromXml($specs['xml']) as $row) {
                    $rows[$row['identifier']] = $row;
                }
            }

            $rows = array_values($rows);
            $this->rememberLookup($quotation, $make, $families, $rows, true, $failure, $names);
            $quotation->unsetRelation('latestVersion');
            $quotation->load('latestVersion');

            if ($rows === []) {
                return ($failure ?? 'Open GI returned no specifications for '.implode(', ', $families).'.').' The vehicle details are kept and the ABI code is not marked verified.';
            }

            $physical = $this->physicalMatches($quotation, $rows);

            if (count($physical) === 1) {
                $this->selection->confirm($quotation, $user, $physical[0]['identifier'], 'automatic');

                return 'Open GI specification '.implode(', ', $families).' matched this vehicle. ABI '.$physical[0]['abi_code'].' is saved on this version. No rating request was sent.';
            }

            if (count($physical) > 1) {
                return 'Open GI returned '.count($physical).' specifications for '.implode(', ', $families).'. Choose the correct vehicle. No ABI code was guessed and no rating request was sent.';
            }

            return 'Open GI returned '.count($rows).' specifications for '.implode(', ', $families).'. None match the engine, year, fuel, transmission, and body. The vehicle details are kept and the ABI code is not marked verified.';
        } finally {
            $lock->release();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function candidates(Quotation $quotation): array
    {
        $values = $this->values($quotation);

        return $this->selection->candidates($values['values'], $values['selections']);
    }

    private function guard(Quotation $quotation, User $user): void
    {
        abort_unless($quotation->product?->code === 'private_car', 404);
        abort_unless($user->hasPermission('integrations.uat-rate'), 403);
        abort_unless($this->settings->lookupsAuthorised() || $this->settings->uatDiagnosticRatingEnabled(), 403);
        abort_unless($this->settings->addressesMatch(), 403);
    }

    private function canRetrieve(Quotation $quotation, ?User $user): bool
    {
        return $quotation->product?->code === 'private_car'
            && $user instanceof User
            && $user->hasPermission('quotes.create')
            && ($this->settings->lookupsAuthorised() || $this->settings->uatDiagnosticRatingEnabled())
            && $this->settings->addressesMatch();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function physicalMatches(Quotation $quotation, array $rows): array
    {
        $values = $this->values($quotation);
        $split = $this->catalogue->partitionRows($rows, $values['values'], $values['selections'], $values['snapshot']);
        $physical = $split['compatible'];

        foreach ($split['conflicts'] as $conflict) {
            $reasons = is_array($conflict['lookup_conflicts'] ?? null) ? $conflict['lookup_conflicts'] : [];
            $abiOnly = $reasons !== [];

            foreach ($reasons as $reason) {
                if (! str_contains((string) $reason, 'ABI')) {
                    $abiOnly = false;
                }
            }

            if ($abiOnly) {
                $physical[] = $conflict;
            }
        }

        return $physical;
    }

    /**
     * @param  list<string>  $families
     * @param  list<array<string, mixed>>  $rows
     */
    private function rememberLookup(Quotation $quotation, ?string $make, array $families, array $rows, bool $requested, ?string $note, array $modelNames = []): void
    {
        $version = $quotation->latestVersion;

        if ($version === null) {
            return;
        }

        $proposal = is_array($version->proposal_data) ? $version->proposal_data : [];
        $alternatives = [];

        foreach ($rows as $row) {
            $abi = trim((string) ($row['abi_code'] ?? ''));

            if ($abi !== '') {
                $alternatives[$abi] = $abi;
            }
        }

        $proposal['open_gi_lookup'] = [
            'fresh' => $requested,
            'provider' => 'open_gi',
            'operation' => 'getVehicleSpecs',
            'retrieved_at' => now()->toIso8601String(),
            'make' => $make,
            'families' => array_values($families),
            'model_names' => array_values(array_unique($modelNames)),
            'returned' => count($rows),
            'alternative_abis' => array_values($alternatives),
            'note' => $note,
            'specifications' => $rows,
        ];
        $version->proposal_data = $proposal;
        $version->save();
    }

    /**
     * @return array{ok: bool, message: string, xml: string, parsed: array<string, mixed>}
     */
    private function fetch(Quotation $quotation, User $user, string $operation, string $make, ?string $model): array
    {
        $before = IntegrationAuditEvent::query()->where('operation', $operation)->max('id');
        $message = $this->call($quotation, $user, $operation, $make, $model);
        $event = IntegrationAuditEvent::query()->where('operation', $operation)->latest('id')->first();
        $created = $event !== null && $event->getKey() !== $before && $event->status === 'ok';
        $meta = $created && is_array($event->response_meta) ? $event->response_meta : [];
        $xml = is_string($meta['response_xml'] ?? null) ? $meta['response_xml'] : '';

        try {
            $parsed = $xml === '' ? [] : $this->responses->parse($xml);
        } catch (HostedQuotesException) {
            $parsed = [];
            $xml = '';
        }

        return [
            'ok' => $created && $xml !== '',
            'message' => $message,
            'xml' => $xml,
            'parsed' => $parsed,
        ];
    }

    private function call(Quotation $quotation, User $user, string $operation, string $make, ?string $model): string
    {
        $brand = $quotation->brand;
        abort_if($brand === null, 404);
        $lock = Cache::lock('motor-catalogue-'.$quotation->id.'-'.$operation, 60);

        if (! $lock->get()) {
            return 'A catalogue request is already in progress. No further request was sent.';
        }

        try {
            try {
                if ($operation === 'getVehicleModels') {
                    $this->permit->grantVehicleModels($this->settings, $make);
                    $response = $this->client->getVehicleModels($brand, $make);
                } else {
                    $this->permit->grantVehicleSpecs($this->settings, $make, (string) $model);
                    $response = $this->client->getVehicleSpecs($brand, $make, (string) $model);
                }
            } catch (HostedQuotesException $exception) {
                $this->activity->record($quotation, 'motor_vehicle.catalogue_failed', $exception->getMessage(), $quotation->customer_id, [
                    'operation' => $operation,
                    'called' => true,
                ]);

                return $exception->getMessage();
            }

            $this->tag($operation, $make, $model);
            $parsed = is_array($response['parsed'] ?? null) ? $response['parsed'] : [];
            $count = $operation === 'getVehicleModels'
                ? count(is_array($parsed['models'] ?? null) ? $parsed['models'] : [])
                : count(is_array($parsed['specifications'] ?? null) ? $parsed['specifications'] : []);
            $message = $count === 0
                ? 'Open GI returned no '.$operation.' records for '.$make.($model === null ? '' : ' '.$model).'. The vehicle details were kept and no ABI code was marked verified.'
                : 'Open GI returned '.$count.' '.$operation.' records for '.$make.($model === null ? '' : ' '.$model).'. No rating request was sent.';

            $this->activity->record($quotation, 'motor_vehicle.catalogue', $message, $quotation->customer_id, [
                'operation' => $operation,
                'records' => $count,
                'called' => true,
            ]);

            return $message;
        } finally {
            $lock->release();
        }
    }

    private function tag(string $operation, string $make, ?string $model): void
    {
        $event = IntegrationAuditEvent::query()->where('operation', $operation)->latest('id')->first();

        if ($event === null) {
            return;
        }

        $meta = is_array($event->request_meta) ? $event->request_meta : [];
        $meta['vehicle_make'] = $make;
        $meta['vehicle_model'] = $model;
        $event->request_meta = $meta;
        $event->save();
    }

    private function make(Quotation $quotation): ?string
    {
        $brand = $quotation->brand;
        $values = $this->values($quotation);
        $selection = is_array($values['selections']['make'] ?? null) ? $values['selections']['make'] : [];
        $names = array_values(array_unique(array_filter([
            $this->alphanumeric((string) ($values['snapshot']['make'] ?? '')),
            $this->alphanumeric((string) ($values['values']['make'] ?? '')),
            $this->alphanumeric((string) ($selection['label'] ?? '')),
            $this->alphanumeric((string) ($selection['vt_code'] ?? '')),
            $this->alphanumeric((string) ($selection['vt_description'] ?? '')),
        ])));

        if ($brand !== null) {
            $matched = [];

            foreach ($this->enumerations->providerOptions($brand, 'Motor', 'UQR26') as $code => $label) {
                $labelKey = $this->alphanumeric((string) $label);
                $codeKey = $this->alphanumeric((string) $code);
                $exact = in_array($labelKey, $names, true) || in_array($codeKey, $names, true);
                $prefix = ! $exact && strlen((string) ($values['snapshot']['make'] ?? '')) >= 4
                    && $labelKey !== ''
                    && str_starts_with($labelKey, $this->alphanumeric((string) $values['snapshot']['make']));

                if ($exact || $prefix) {
                    $matched[(string) $label] = $exact ? 0 : 1;
                }
            }

            if (count($matched) === 1) {
                return (string) array_key_first($matched);
            }

            if ($matched !== []) {
                return null;
            }
        }

        $description = trim((string) ($selection['vt_description'] ?? ''));
        $code = $this->alphanumeric((string) ($selection['vt_code'] ?? ''));

        if ($description !== '' && $this->alphanumeric($description) !== $code && strlen($this->alphanumeric($description)) >= 3) {
            return $description;
        }

        return null;
    }

    /**
     * @param  list<array{name: string, specifications_stored: bool}>  $families
     * @param  list<array{name: string, specifications_stored: bool}>  $stored
     */
    private function message(?string $make, array $families, array $stored): string
    {
        if ($make === null) {
            return 'Open GI has no single stored manufacturer name for this vehicle. The vehicle details can be saved. The ABI code is not marked verified.';
        }

        if ($this->families($make) === []) {
            return 'Open GI model families for '.$make.' have not been retrieved. One explicit lookup retrieves that manufacturer only.';
        }

        if ($families === []) {
            return 'Stored Open GI model families for '.$make.' do not match this model. The vehicle details can be saved. The ABI code is not marked verified.';
        }

        if ($stored === []) {
            return 'Matching Open GI model families are stored for '.$make.'. One explicit lookup retrieves the specifications for the family you choose.';
        }

        return 'Stored Open GI specifications for '.$make.' do not match the engine, year, fuel, transmission, and body. The vehicle details can be saved. The ABI code is not marked verified.';
    }

    /**
     * @return list<array{name: string, specifications_stored: bool}>
     */
    private function matchingFamilies(Quotation $quotation, string $make): array
    {
        $values = $this->values($quotation);
        $model = trim((string) ($values['values']['model'] ?? ''));

        if ($model === '') {
            $model = trim((string) ($values['snapshot']['model'] ?? ''));
        }

        $tokens = $this->tokens($model);
        $compactModel = $this->alphanumeric($model);
        $matches = [];

        foreach ($this->families($make) as $family) {
            $familyKey = $this->alphanumeric($family);
            $contained = strlen($familyKey) >= 3 && $compactModel !== '' && str_contains($compactModel, $familyKey);

            if (! $this->familyMatches($familyKey, $tokens) && ! $contained) {
                continue;
            }

            $matches[] = [
                'name' => $family,
                'specifications_stored' => $this->specificationsStored($make, $family),
            ];
        }

        usort($matches, fn (array $left, array $right): int => strlen($right['name']) <=> strlen($left['name']));

        return array_slice($matches, 0, 8);
    }

    /**
     * @return list<string>
     */
    private function families(string $make): array
    {
        if (! Schema::hasTable('integration_audit_events')) {
            return [];
        }

        $wanted = $this->alphanumeric($make);
        $names = [];

        foreach (IntegrationAuditEvent::query()->where('operation', 'getVehicleModels')->where('status', 'ok')->orderBy('id')->get() as $audit) {
            $meta = is_array($audit->request_meta) ? $audit->request_meta : [];
            $tagged = $this->alphanumeric((string) ($meta['vehicle_make'] ?? ''));
            $xml = is_array($audit->response_meta) ? (string) ($audit->response_meta['response_xml'] ?? '') : '';

            if ($tagged !== '') {
                if ($tagged !== $wanted) {
                    continue;
                }
            } elseif (! str_contains($this->alphanumeric($xml), $wanted)) {
                continue;
            }

            try {
                $parsed = $this->responses->parse($xml);
            } catch (HostedQuotesException) {
                continue;
            }

            foreach ($parsed['models'] as $model) {
                $name = trim((string) ($model['name'] ?? ''));

                if ($name !== '') {
                    $names[$name] = $name;
                }
            }
        }

        return array_values($names);
    }

    private function specificationsStored(string $make, string $model): bool
    {
        $makeKey = $this->alphanumeric($make);
        $modelKey = $this->alphanumeric($model);

        foreach ($this->catalogue->specifications() as $specification) {
            if ($this->alphanumeric((string) $specification['make']) === $makeKey
                && $this->alphanumeric((string) $specification['model_family']) === $modelKey) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{values: array<string, mixed>, selections: array<string, mixed>, snapshot: array<string, mixed>}
     */
    private function values(Quotation $quotation): array
    {
        $proposal = $quotation->latestVersion?->proposal_data;
        $proposal = is_array($proposal) ? $proposal : [];
        $risk = is_array($proposal['motor_risk'] ?? null) ? $proposal['motor_risk'] : [];
        $values = is_array($risk['values'] ?? null) ? $risk['values'] : [];
        $snapshot = json_decode((string) ($values['vehicle_lookup_snapshot'] ?? ''), true);

        return [
            'values' => $values,
            'selections' => is_array($risk['selections'] ?? null) ? $risk['selections'] : [],
            'snapshot' => is_array($snapshot) ? $snapshot : [],
        ];
    }

    /**
     * @param  list<string>  $tokens
     */
    private function familyMatches(string $family, array $tokens): bool
    {
        preg_match_all('/[A-Z]+|\d+/', $family, $matches);
        $parts = $matches[0] ?? [];

        if ($parts === []) {
            return false;
        }

        foreach ($parts as $part) {
            if (! in_array($part, $tokens, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function tokens(string $value): array
    {
        $parts = preg_split('/[^A-Za-z0-9]+/', strtoupper($value)) ?: [];

        return array_values(array_filter($parts, fn (string $part): bool => $part !== ''));
    }

    private function alphanumeric(string $value): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', $value));
    }
}
