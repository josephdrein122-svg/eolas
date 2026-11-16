<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesException;
use App\Integrations\HostedQuotes\HostedQuotesVehicleResponse;
use App\Models\IntegrationAuditEvent;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Vehicle specifications already returned by Open GI getVehicleSpecs.
 * A stored response is matched to the quotation. No specification is chosen here.
 */
class OpenGiVehicleCatalogue
{
    public const CACHE_KEY = 'open-gi.vehicle-specs.v1';

    public function __construct(private HostedQuotesVehicleResponse $responses) {}

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function specifications(): array
    {
        $stored = Cache::remember(self::CACHE_KEY, now()->addHour(), function (): array {
            if (! Schema::hasTable('integration_audit_events')) {
                return [];
            }

            $parsed = [];

            foreach (IntegrationAuditEvent::query()->where('operation', 'getVehicleSpecs')->where('status', 'ok')->orderBy('id')->get(['response_meta']) as $audit) {
                $xml = is_array($audit->response_meta) ? (string) ($audit->response_meta['response_xml'] ?? '') : '';

                foreach ($this->read($xml) as $specification) {
                    $parsed[$specification['identifier']] = $specification;
                }
            }

            return $parsed;
        });

        return array_values(is_array($stored) ? $stored : []);
    }

    /**
     * @param  array<string, mixed>  $specification
     * @param  array<string, mixed>  $snapshot
     * @return list<string>
     */
    /**
     * @param  list<array<string, mixed>>|null  $knownSpecifications
     * @return list<string>
     */
    public function lookupConflict(array $specification, array $snapshot, ?array $knownSpecifications = null): array
    {
        $reasons = [];
        $lookupBody = $this->bodyStyle((string) ($snapshot['body'] ?? ''));
        $specBody = $this->bodyStyle((string) ($specification['body_type'] ?? '').' '.(string) ($specification['body'] ?? ''));

        if ($lookupBody !== '' && $specBody !== '' && $lookupBody !== $specBody) {
            $reasons[] = 'The registration lookup is a '.$lookupBody.' and this specification is a '.$specBody.'.';
        }

        $lookupDoors = $this->digits($snapshot['doors'] ?? null);

        if ($lookupDoors === '' && preg_match('/(\d+)\s*door/i', (string) ($snapshot['body'] ?? ''), $doors) === 1) {
            $lookupDoors = $doors[1];
        }

        $specDoors = $this->digits($specification['doors'] ?? null);

        if ($lookupDoors !== '' && $specDoors !== '' && $lookupDoors !== $specDoors) {
            $reasons[] = 'The registration lookup has '.$lookupDoors.' doors and this specification has '.$specDoors.'.';
        }

        $lookupAbi = $this->digits($snapshot['abi_code'] ?? null);

        if ($lookupAbi === '') {
            $reference = $this->digits($snapshot['nvt_abi_code'] ?? null);
            $lookupAbi = $this->knownAbi($reference, $knownSpecifications) ? $reference : '';
        }

        $specificationAbi = $this->digits($specification['abi_code'] ?? null);

        if ($lookupAbi !== '' && $specificationAbi !== '' && $lookupAbi !== $specificationAbi) {
            $reasons[] = 'The registration lookup ABI is '.$lookupAbi.' and this specification ABI is '.$specificationAbi.'.';
        }

        return $reasons;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $identifier): ?array
    {
        foreach ($this->specifications() as $specification) {
            if ($specification['identifier'] === $identifier) {
                return $specification;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $selections
     * @param  array<string, mixed>  $snapshot
     * @return list<array<string, mixed>>
     */
    public function matching(array $values, array $selections, array $snapshot): array
    {
        return $this->partition($values, $selections, $snapshot)['compatible'];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $selections
     * @param  array<string, mixed>  $snapshot
     * @return list<array<string, mixed>>
     */
    public function conflicting(array $values, array $selections, array $snapshot): array
    {
        return $this->partition($values, $selections, $snapshot)['conflicts'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rowsFromXml(string $xml): array
    {
        return $this->read($xml);
    }

    /**
     * @param  list<string>  $providerFamilies
     * @return list<string>
     */
    public function relevantFamilies(array $providerFamilies, string $model): array
    {
        $tokens = $this->tokens($model);
        $modelKey = $this->alphanumeric($model);
        $matched = [];

        foreach ($providerFamilies as $name) {
            $family = $this->alphanumeric($name);

            if ($family === '') {
                continue;
            }

            $tokenMatch = $this->familyMatches($family, $tokens);
            $contained = strlen($family) >= 3 && $modelKey !== '' && str_contains($modelKey, $family);

            if ($tokenMatch || $contained) {
                $matched[$family] = $name;
            }
        }

        $kept = [];

        foreach ($matched as $family => $name) {
            if (strlen($family) <= 2) {
                $hasLonger = false;

                foreach ($matched as $other => $ignored) {
                    if (strlen((string) $other) > strlen($family)) {
                        $hasLonger = true;
                    }
                }

                if ($hasLonger) {
                    continue;
                }
            }

            $kept[$family] = $name;
        }

        uksort($kept, fn (string $left, string $right): int => strlen($right) <=> strlen($left));

        return array_values(array_slice($kept, 0, 3));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $selections
     * @param  array<string, mixed>  $snapshot
     * @return array{compatible: list<array<string, mixed>>, conflicts: list<array<string, mixed>>}
     */
    public function partitionRows(array $rows, array $values, array $selections, array $snapshot): array
    {
        return $this->partition($values, $selections, $snapshot, $rows);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $selections
     * @param  array<string, mixed>  $snapshot
     * @param  list<array<string, mixed>>|null  $supplied
     * @return array{compatible: list<array<string, mixed>>, conflicts: list<array<string, mixed>>}
     */
    private function partition(array $values, array $selections, array $snapshot, ?array $supplied = null): array
    {
        $specifications = $supplied ?? $this->specifications();
        $model = trim((string) ($values['model'] ?? ''));

        if ($model === '') {
            $model = trim((string) ($snapshot['model'] ?? ''));
        }

        $modelTokens = $this->tokens($model);
        $engine = $this->digits($values['engine_size'] ?? null);

        if ($engine === '') {
            $engine = $this->digits($snapshot['engine_size'] ?? null);
        }

        $year = (int) $this->digits($values['year'] ?? null);

        if ($year === 0) {
            $year = (int) $this->digits($snapshot['year'] ?? null);
        }

        $makes = $this->names($values, $selections, $snapshot, 'make');
        $fuels = $this->names($values, $selections, $snapshot, 'fuel');
        $transmission = $this->alphanumeric((string) ($snapshot['transmission'] ?? ''));
        $families = [];

        foreach ($specifications as $specification) {
            $family = $this->alphanumeric((string) $specification['model_family']);

            if ($family !== '' && $this->named($specification['make'], $makes) && $this->familyMatches($family, $modelTokens)) {
                $families[$family] = strlen($family);
            }
        }

        if ($families === [] || $engine === '' || $year === 0) {
            return ['compatible' => [], 'conflicts' => []];
        }

        arsort($families);
        $family = (string) array_key_first($families);
        $matches = [];

        foreach ($specifications as $specification) {
            if ($this->alphanumeric((string) $specification['model_family']) !== $family) {
                continue;
            }

            if ($this->digits($specification['engine_capacity']) !== $engine) {
                continue;
            }

            if (! $this->yearCovers($specification, $year)) {
                continue;
            }

            if (! $this->named($specification['fuel_type'], $fuels)) {
                continue;
            }

            if (! $this->transmissionMatches((string) $specification['transmission_type'], $transmission)) {
                continue;
            }

            if (! $this->typeMatches((string) $specification['type'], $modelTokens)) {
                continue;
            }

            $matches[] = $specification;
        }

        $compatible = [];
        $conflicts = [];

        foreach ($matches as $specification) {
            $reasons = $this->lookupConflict($specification, $snapshot, $specifications);
            $specification['lookup_conflicts'] = $reasons;

            if ($reasons === []) {
                $compatible[] = $specification;
            } else {
                $conflicts[] = $specification;
            }
        }

        $sort = function (array $left, array $right): int {
            return [(int) $left['doors'], $left['identifier']] <=> [(int) $right['doors'], $right['identifier']];
        };
        usort($compatible, $sort);
        usort($conflicts, $sort);

        return ['compatible' => $compatible, 'conflicts' => $conflicts];
    }

    private function bodyStyle(string $value): string
    {
        $text = strtolower($value);

        foreach (['hatchback', 'saloon', 'estate', 'coupe', 'convertible', 'cabriolet', 'mpv', 'suv'] as $style) {
            if (str_contains($text, $style)) {
                return $style;
            }
        }

        return '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function read(string $xml): array
    {
        if (trim($xml) === '') {
            return [];
        }

        try {
            $parsed = $this->responses->parse($xml);
        } catch (HostedQuotesException) {
            return [];
        }

        $context = $this->context($xml);
        $rows = [];

        foreach ($parsed['specifications'] as $specification) {
            if (! is_array($specification)) {
                continue;
            }

            $identifier = trim((string) ($specification['identifier'] ?? ''));
            $abiCode = trim((string) ($specification['abi_code'] ?? ''));
            $place = $context[$identifier] ?? null;

            if ($identifier === '' || $abiCode === '' || $abiCode === $identifier || ! is_array($place)) {
                continue;
            }

            $rows[] = $this->row($specification, $place['make'], $place['model_family'], $identifier, $abiCode);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $specification
     * @return array<string, mixed>
     */
    private function row(array $specification, string $make, string $modelFamily, string $identifier, string $abiCode): array
    {
        $doors = trim((string) ($specification['doors'] ?? ''));
        $body = trim((string) ($specification['body_type'] ?? ''));
        $engine = $this->digits($specification['engine_capacity'] ?? null);
        $fuel = trim((string) ($specification['fuel_type'] ?? ''));
        $transmission = trim((string) ($specification['transmission_type'] ?? ''));
        $type = trim((string) ($specification['type'] ?? ''));
        $starts = trim((string) ($specification['year_production_starts'] ?? ''));
        $ends = trim((string) ($specification['year_production_end'] ?? ''));
        $bodyText = trim(($doors !== '' ? $doors.'-door ' : '').strtolower($body));
        $produced = $ends === '' || $ends === '0' ? $starts.' onwards' : $starts.'-'.$ends;

        return [
            'identifier' => $identifier,
            'abi_code' => $abiCode,
            'make' => $make,
            'model_family' => $modelFamily,
            'type' => $type,
            'doors' => $doors,
            'body_type' => $body,
            'body' => $bodyText,
            'engine_capacity' => $engine,
            'year_production_starts' => $starts,
            'year_production_end' => $ends,
            'fuel_type' => $fuel,
            'transmission_type' => $transmission,
            'description' => trim($make.' '.$modelFamily.', '.$type.', '.$bodyText.', '.$engine.'cc, '.strtolower($fuel).', '.strtolower($transmission).', produced '.$produced),
        ];
    }

    /**
     * @return array<string, array{make: string, model_family: string}>
     */
    private function context(string $xml): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded !== true) {
            return [];
        }

        $context = [];

        foreach ($document->getElementsByTagName('Make') as $make) {
            if (! $make instanceof DOMElement) {
                continue;
            }

            foreach ($make->getElementsByTagName('Model') as $model) {
                if (! $model instanceof DOMElement || $model->parentNode !== $make) {
                    continue;
                }

                foreach ($model->getElementsByTagName('Spec') as $spec) {
                    if (! $spec instanceof DOMElement) {
                        continue;
                    }

                    $identifier = $spec->getAttribute('Identifier');

                    if ($identifier !== '') {
                        $context[$identifier] = [
                            'make' => $make->getAttribute('Name'),
                            'model_family' => $model->getAttribute('Name'),
                        ];
                    }
                }
            }
        }

        return $context;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $selections
     * @param  array<string, mixed>  $snapshot
     * @return list<string>
     */
    private function names(array $values, array $selections, array $snapshot, string $field): array
    {
        $selection = is_array($selections[$field] ?? null) ? $selections[$field] : [];
        $names = [
            $this->alphanumeric((string) ($snapshot[$field] ?? '')),
            $this->alphanumeric((string) ($selection['vt_description'] ?? '')),
            $this->alphanumeric((string) ($selection['abi_description'] ?? '')),
            $this->alphanumeric((string) ($selection['label'] ?? '')),
            $this->alphanumeric((string) ($values[$field] ?? '')),
        ];

        return array_values(array_unique(array_filter($names, fn (string $name): bool => $name !== '')));
    }

    /**
     * @param  list<string>  $modelTokens
     */
    private function familyMatches(string $family, array $modelTokens): bool
    {
        preg_match_all('/[A-Z]+|\d+/', $family, $matches);
        $parts = $matches[0] ?? [];

        if ($parts === []) {
            return false;
        }

        foreach ($parts as $part) {
            if (! in_array($part, $modelTokens, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $names
     */
    private function named(mixed $value, array $names): bool
    {
        return in_array($this->alphanumeric((string) $value), $names, true);
    }

    /**
     * @param  array<string, mixed>  $specification
     */
    private function yearCovers(array $specification, int $year): bool
    {
        $starts = (int) $this->digits($specification['year_production_starts'] ?? null);
        $ends = (int) $this->digits($specification['year_production_end'] ?? null);

        if ($year < $starts) {
            return false;
        }

        return $ends === 0 || $year <= $ends;
    }

    private function transmissionMatches(string $specification, string $snapshot): bool
    {
        if ($snapshot === '') {
            return true;
        }

        $provider = $this->alphanumeric($specification);

        return $provider === $snapshot || ($snapshot === 'AUTO' && str_starts_with($provider, 'AUTO'));
    }

    /**
     * @param  list<string>  $modelTokens
     */
    private function typeMatches(string $type, array $modelTokens): bool
    {
        $tokens = $this->tokens($type);

        if ($tokens === []) {
            return false;
        }

        foreach ($tokens as $token) {
            if (! in_array($token, $modelTokens, true)) {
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

    /**
     * @param  list<array<string, mixed>>|null  $specifications
     */
    private function knownAbi(string $abi, ?array $specifications = null): bool
    {
        if ($abi === '') {
            return false;
        }

        foreach ($specifications ?? $this->specifications() as $specification) {
            if ($this->digits($specification['abi_code'] ?? null) === $abi) {
                return true;
            }
        }

        return false;
    }

    private function digits(mixed $value): string
    {
        return (string) preg_replace('/\D/', '', (string) $value);
    }
}
