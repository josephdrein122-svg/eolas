<?php

namespace App\Integrations\HostedQuotes;

use App\Models\Brand;
use App\Models\HostedQuoteConfiguration;
use App\Models\HostedQuoteList;
use App\Models\HostedQuoteValue;
use App\Models\Scopes\BrandScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class HostedQuotesEnumerationService
{
    /** @var array<string, HostedQuoteList|null> */
    private array $cachedLists = [];

    /** @var array<string, true> */
    private array $catalogues = [];

    public function __construct(
        private HostedQuotesResponseParser $parser,
        private HostedQuotesSettings $settings,
        private HostedQuotesAudit $audit,
        private HostedQuotesSchemeService $schemes,
        private HostedQuotesAccountRecords $records,
    ) {}

    /**
     * Load the lists for one screen in a single query. Later reads in this request reuse them.
     *
     * @param  list<string>  $listNames
     * @param  list<string>  $fieldPaths
     */
    public function preloadProviderLists(Brand $brand, string $product, array $listNames, array $fieldPaths): void
    {
        $listNames = array_values(array_unique(array_filter($listNames, fn (mixed $name): bool => is_string($name) && $name !== '')));
        $fieldPaths = array_values(array_unique(array_filter($fieldPaths, fn (mixed $path): bool => is_string($path) && $path !== '' && $path !== 'None')));

        if ($listNames === [] && $fieldPaths === []) {
            return;
        }

        $this->ensureCatalogue($brand, $product);
    }

    public function forgetProviderListCache(Brand $brand): void
    {
        Cache::forever($this->providerListVersionKey($brand), (string) now()->getTimestamp());
        $this->cachedLists = [];
        $this->catalogues = [];
    }

    public function forgetCachedLists(): void
    {
        $this->cachedLists = [];
    }

    /**
     * @return array{created: list<string>, changed: list<string>, removed: list<string>}
     */
    public function importRecordedFixtures(Brand $brand): array
    {
        $summary = ['created' => [], 'changed' => [], 'removed' => []];
        $this->rememberConfiguration($brand, 'Motor', 'motor');
        $names = $this->parser->parse($this->fixture('motor-list-names.xml'));

        foreach ($names['list_names'] as $name) {
            $this->listRow($brand, 'Motor', $name, '', 'success', 'fixture', null);
        }

        foreach ([
            'list-payment.xml' => '',
            'list-occupation.xml' => 'Person/Occupation/OccType',
        ] as $file => $fieldPath) {
            $parsed = $this->parser->parse($this->fixture($file));
            foreach ($parsed['lists'] as $list) {
                $changes = $this->replaceValues($brand, 'Motor', $list['name'], $fieldPath, $list['items'], [
                    'abi_list_name' => $list['abi_list_name'],
                    'ogi_list_name' => $list['ogi_list_name'],
                ]);
                $summary['created'] = [...$summary['created'], ...$changes['created']];
                $summary['changed'] = [...$summary['changed'], ...$changes['changed']];
                $summary['removed'] = [...$summary['removed'], ...$changes['removed']];
            }
        }

        $this->schemes->importRecorded($brand, 'Motor', $this->fixture('schemes-motor.xml'));
        $this->recordHomeActivation($brand);
        $this->audit->record($brand, 'fixture-refresh', 'ok', 'Motor', 'Recorded fixtures were stored. No external request was sent.');

        return $summary;
    }

    /**
     * Stores list names from a verified getListNames response.
     * Values already stored for a list are kept when that list is absent from the response.
     *
     * @return array{created: list<string>, absent: list<string>}
     */
    public function storeVerifiedListNames(Brand $brand, string $product, string $xml): array
    {
        $parsed = $this->parser->parse($xml);
        $names = $parsed['list_names'];
        $created = [];

        $kept = [];

        foreach ($names as $name) {
            $existing = $this->findList($brand, $product, $name);
            $storedName = $existing instanceof HostedQuoteList && strcasecmp($existing->list_name, $name) === 0
                ? $existing->list_name
                : $name;

            if (! $existing instanceof HostedQuoteList) {
                $created[] = $name;
            }

            $this->listRow(
                $brand,
                $product,
                $storedName,
                $existing instanceof HostedQuoteList ? (string) $existing->field_path : '',
                'success',
                'provider',
                null,
            );
            $kept[] = $storedName;
        }

        $absent = [];

        if ($names !== []) {
            $missing = $this->records->lists($brand)
                ->where('ogi_product', $product)
                ->whereNotIn('list_name', $kept)
                ->where('list_name', 'not like', 'field:%')
                ->where('list_name', 'not like', 'diagnostic:%')
                ->get();

            foreach ($missing as $list) {
                $list->update([
                    'fetch_status' => 'absent',
                    'refreshed_at' => now(),
                ]);
                $absent[] = $list->list_name;
            }
        }

        return compact('created', 'absent');
    }

    public function scheduledRefresh(Brand $brand): string
    {
        $this->audit->record(
            $brand,
            'getListNames',
            'not_authorised',
            'Motor',
            'Scheduled refresh did not contact Open GI. The last stored lists remain.',
        );

        return 'kept';
    }

    public function applyResponseWithoutReplacingOnFailure(Brand $brand, string $product, string $xml): bool
    {
        try {
            $this->parser->parse($xml);
        } catch (HostedQuotesException $exception) {
            $this->audit->record(
                $brand,
                'getList',
                $exception->classification,
                $product,
                $exception->getMessage(),
                null,
                $exception->providerCode,
                $exception->providerMessage,
            );

            return false;
        }

        return true;
    }

    /**
     * Active cached codes for one list. An empty result means the values have not been stored.
     *
     * @return array<string, string>
     */
    public function activeOptions(Brand $brand, string $product, string $listName): array
    {
        $list = $this->findList($brand, $product, $listName);

        if (! $list instanceof HostedQuoteList) {
            return [];
        }

        $options = [];

        foreach ($this->activeValues($list)->sortBy(fn (HostedQuoteValue $value): string => $value->abi_code.'|'.$value->vt_code) as $value) {
            $code = $value->abi_code !== '' ? $value->abi_code : $value->vt_code;
            $label = $value->abi_description ?: $value->vt_description ?: $code;

            if ($code !== '') {
                $options[$code] = $label;
            }
        }

        return $options;
    }

    /**
     * Genuine provider values for one Hosted eQuotes account. A fixture or another account is not included.
     * The option key is the ABI code when Open GI sent one, otherwise the vtCode in its original case.
     *
     * @return array<string, string>
     */
    public function providerOptions(Brand $brand, string $product, string $listName): array
    {
        $list = $this->providerList($brand, $product, $listName);

        if (! $list instanceof HostedQuoteList) {
            return [];
        }

        $values = $this->activeValues($list)->sortBy(function (HostedQuoteValue $value): string {
            $order = ctype_digit($value->vt) ? str_pad($value->vt, 8, '0', STR_PAD_LEFT) : $value->vt;

            return $order.'|'.$value->vt_code;
        });
        $options = [];

        foreach ($values as $value) {
            $code = $value->abi_code !== '' ? $value->abi_code : $value->vt_code;
            $label = $value->vt_description ?: $value->abi_description ?: $code;

            if ($code !== '') {
                $options[$code] = $label;
            }
        }

        return $options;
    }

    /**
     * @return array{vt: string, vt_code: string, vt_description: string, abi_code: string, abi_description: string}|null
     */
    public function providerIdentifiers(Brand $brand, string $product, string $listName, string $code): ?array
    {
        $list = $this->providerList($brand, $product, $listName);

        if (! $list instanceof HostedQuoteList) {
            return null;
        }

        foreach ($this->activeValues($list) as $value) {
            $key = $value->abi_code !== '' ? $value->abi_code : $value->vt_code;

            if ($key === $code) {
                return [
                    'vt' => (string) $value->vt,
                    'vt_code' => (string) $value->vt_code,
                    'vt_description' => (string) ($value->vt_description ?? ''),
                    'abi_code' => (string) $value->abi_code,
                    'abi_description' => (string) ($value->abi_description ?? ''),
                ];
            }
        }

        return null;
    }

    /**
     * @return array{retrieved: bool, count: int, refreshed_at: ?string, status: string, error: ?string, values: list<array{abi_code: string, abi_description: string, vt: string, vt_code: string, vt_description: string}>}
     */
    public function providerSummary(Brand $brand, string $product, string $listName): array
    {
        $list = $this->providerList($brand, $product, $listName);
        $attempt = $this->providerAttempt($brand, $product, $listName);
        $recorded = $list ?? $attempt ?? $this->findList($brand, $product, $listName);
        $metadata = is_array($recorded?->metadata) ? $recorded->metadata : [];
        $error = is_string($metadata['last_error'] ?? null) && $metadata['last_error'] !== '' ? $metadata['last_error'] : null;
        $code = is_string($metadata['last_error_code'] ?? null) ? $metadata['last_error_code'] : '';

        if ($code !== '') {
            $error = trim($code.($error !== null ? ' '.$error : ''));
        }

        if (! $list instanceof HostedQuoteList) {
            return [
                'retrieved' => false,
                'count' => 0,
                'refreshed_at' => null,
                'status' => $error !== null ? 'Open GI error' : 'Not retrieved',
                'error' => $error,
                'values' => [],
            ];
        }

        $values = [];

        foreach ($this->activeValues($list)->sortBy(function (HostedQuoteValue $value): string {
            $order = ctype_digit($value->vt) ? str_pad($value->vt, 8, '0', STR_PAD_LEFT) : $value->vt;

            return $order.'|'.$value->vt_code;
        }) as $value) {
            $values[] = [
                'abi_code' => (string) $value->abi_code,
                'abi_description' => (string) ($value->abi_description ?? ''),
                'vt' => (string) $value->vt,
                'vt_code' => (string) $value->vt_code,
                'vt_description' => (string) ($value->vt_description ?? ''),
            ];
        }

        return [
            'retrieved' => true,
            'count' => count($values),
            'refreshed_at' => $list->last_success_at?->timezone((string) config('app.timezone'))->format('j M Y, H:i'),
            'status' => 'Retrieved',
            'error' => $error,
            'values' => $values,
        ];
    }

    public function recordProviderFailure(Brand $brand, string $product, string $listName, string $fieldPath, string $message, ?string $providerCode): void
    {
        $this->forgetCachedLists();
        $error = [
            'last_error' => $message,
            'last_error_code' => $providerCode ?? '',
            'last_error_at' => now()->toIso8601String(),
        ];
        $existing = $this->records->lists($brand)
            ->where('environment', $this->settings->environment())
            ->where('ogi_product', $product)
            ->where('country', $this->settings->country())
            ->where('list_name', $listName)
            ->where('field_path', $fieldPath)
            ->first();

        if ($existing instanceof HostedQuoteList) {
            $metadata = is_array($existing->metadata) ? $existing->metadata : [];
            $existing->metadata = array_merge($metadata, $error);
            $existing->refreshed_at = now();
            $existing->save();

            return;
        }

        HostedQuoteList::query()->withoutGlobalScope(BrandScope::class)->create([
            'brand_id' => $this->records->storageBrandId($brand),
            'environment' => $this->settings->environment(),
            'ogi_product' => $product,
            'country' => $this->settings->country(),
            'requestor_fingerprint' => $this->settings->fingerprint($brand),
            'list_name' => $listName,
            'field_path' => $fieldPath,
            'fetch_status' => 'provider_error',
            'source' => 'provider',
            'refreshed_at' => now(),
            'metadata' => $error,
        ]);
    }

    public function contains(Brand $brand, string $product, string $listName, string $code): bool
    {
        $list = $this->findList($brand, $product, $listName);

        if (! $list instanceof HostedQuoteList) {
            return false;
        }

        return $this->activeValues($list)->contains(
            fn (HostedQuoteValue $value): bool => $value->abi_code === $code || $value->vt_code === $code,
        );
    }

    /**
     * @param  list<array{abi_code: string, abi_description: string, vt: string, vt_code: string, vt_description: string}>  $items
     * @param  array<string, string>  $metadata
     * @return array{created: list<string>, changed: list<string>, removed: list<string>}
     */
    public function replaceValues(Brand $brand, string $product, string $listName, string $fieldPath, array $items, array $metadata = [], string $source = 'fixture'): array
    {
        if ($source !== 'provider') {
            $genuine = $this->providerList($brand, $product, $listName);

            if ($genuine instanceof HostedQuoteList && strcasecmp($genuine->list_name, $listName) === 0) {
                return ['created' => [], 'changed' => [], 'removed' => []];
            }
        }

        $checksum = hash('sha256', json_encode($items) ?: '');
        $list = $this->listRow($brand, $product, $listName, $fieldPath, 'success', $source, $checksum, $metadata);
        $created = [];
        $changed = [];
        $removed = [];
        $seen = [];

        DB::transaction(function () use ($list, $items, &$created, &$changed, &$seen): void {
            $existing = $list->values()->get()->keyBy(fn (HostedQuoteValue $value): string => $value->abi_code.'|'.$value->vt_code);

            foreach ($items as $item) {
                $abi = $item['abi_code'];
                $vtCode = $item['vt_code'];
                $key = $abi.'|'.$vtCode;
                $seen[] = $key;
                $current = $existing->get($key);

                if (! $current instanceof HostedQuoteValue) {
                    $list->values()->create([
                        'abi_code' => $abi,
                        'abi_description' => $item['abi_description'] !== '' ? $item['abi_description'] : null,
                        'vt' => $item['vt'],
                        'vt_code' => $vtCode,
                        'vt_description' => $item['vt_description'] !== '' ? $item['vt_description'] : null,
                        'status' => 'active',
                        'first_seen_at' => now(),
                        'last_seen_at' => now(),
                        'raw' => $item,
                    ]);
                    $created[] = $list->list_name.':'.$key;

                    continue;
                }

                $different = $current->abi_description !== ($item['abi_description'] !== '' ? $item['abi_description'] : null)
                    || $current->vt_description !== ($item['vt_description'] !== '' ? $item['vt_description'] : null)
                    || $current->vt !== $item['vt']
                    || $current->status !== 'active';

                $current->fill([
                    'abi_description' => $item['abi_description'] !== '' ? $item['abi_description'] : null,
                    'vt' => $item['vt'],
                    'vt_description' => $item['vt_description'] !== '' ? $item['vt_description'] : null,
                    'status' => 'active',
                    'last_seen_at' => now(),
                    'raw' => $item,
                ])->save();

                if ($different) {
                    $changed[] = $list->list_name.':'.$key;
                }
            }
        });

        $list->values()->where('status', 'active')->get()->each(function (HostedQuoteValue $value) use ($seen, $list, &$removed): void {
            $key = $value->abi_code.'|'.$value->vt_code;
            if (! in_array($key, $seen, true)) {
                $value->update(['status' => 'retired']);
                $removed[] = $list->list_name.':'.$key;
            }
        });

        $this->forgetProviderListCache($brand);

        return compact('created', 'changed', 'removed');
    }

    private function recordHomeActivation(Brand $brand): void
    {
        $configuration = $this->rememberConfiguration($brand, 'Home', 'home');

        try {
            $this->parser->parse($this->fixture('home-list-names-3009.xml'));
        } catch (HostedQuotesException $exception) {
            $configuration->update([
                'enabled' => false,
                'rating_authorised' => false,
                'last_error' => $exception->getMessage(),
            ]);
            $this->audit->record(
                $brand,
                'getListNames',
                $exception->classification,
                'Home',
                $exception->getMessage(),
                null,
                $exception->providerCode,
                $exception->providerMessage,
            );
        }
    }

    private function rememberConfiguration(Brand $brand, string $product, ?string $eolasCode): HostedQuoteConfiguration
    {
        return HostedQuoteConfiguration::query()->updateOrCreate(
            [
                'brand_id' => $brand->id,
                'ogi_product' => $product,
                'environment' => $this->settings->environment(),
            ],
            [
                'eolas_product_code' => $eolasCode,
                'country' => $this->settings->country(),
                'requestor_configured' => $this->settings->requestorId($brand) !== '',
                'broker_reference_configured' => $this->settings->brokerReference($brand) !== '',
                'enabled' => $product === 'Motor' && $this->settings->requestorId($brand) !== '',
                'rating_authorised' => false,
            ],
        );
    }

    /**
     * @param  array<string, string>  $metadata
     */
    private function listRow(Brand $brand, string $product, string $listName, string $fieldPath, string $status, string $source, ?string $checksum, array $metadata = []): HostedQuoteList
    {
        $this->forgetCachedLists();

        return HostedQuoteList::query()->withoutGlobalScope(BrandScope::class)->updateOrCreate(
            [
                'brand_id' => $this->records->storageBrandId($brand),
                'environment' => $this->settings->environment(),
                'ogi_product' => $product,
                'country' => $this->settings->country(),
                'requestor_fingerprint' => $this->settings->fingerprint($brand),
                'list_name' => $listName,
                'field_path' => $fieldPath,
            ],
            [
                'checksum' => $checksum,
                'fetch_status' => $status,
                'source' => $source,
                'refreshed_at' => now(),
                'last_success_at' => $status === 'success' ? now() : null,
                'metadata' => $metadata === [] ? null : $metadata,
            ],
        );
    }

    private function providerAttempt(Brand $brand, string $product, string $listName): ?HostedQuoteList
    {
        return $this->records->lists($brand)
            ->where('ogi_product', $product)
            ->where('list_name', $listName)
            ->where('source', 'provider')
            ->where('list_name', 'not like', 'field:%')
            ->where('list_name', 'not like', 'diagnostic:%')
            ->orderByDesc('updated_at')
            ->first();
    }

    private function providerList(Brand $brand, string $product, string $listName): ?HostedQuoteList
    {
        $list = $this->findList($brand, $product, $listName);

        if (! $list instanceof HostedQuoteList || $list->source !== 'provider' || $list->fetch_status !== 'success') {
            return null;
        }

        return $list;
    }

    private function findList(Brand $brand, string $product, string $listName): ?HostedQuoteList
    {
        $this->ensureCatalogue($brand, $product);

        if ($this->cacheHas($brand, $product, 'name', $listName)) {
            $exact = $this->cachedList($brand, $product, 'name', $listName);

            return $exact instanceof HostedQuoteList ? $exact : null;
        }

        $folded = $this->cachedList($brand, $product, 'name', mb_strtolower($listName));

        if ($folded instanceof HostedQuoteList && $folded->source === 'provider' && $folded->fetch_status === 'success') {
            return $folded;
        }

        $base = $this->records->lists($brand)
            ->where('ogi_product', $product);
        $provider = (clone $base)
            ->where('list_name', 'not like', 'field:%')
            ->where('list_name', 'not like', 'diagnostic:%')
            ->where('source', 'provider')
            ->where('fetch_status', 'success')
            ->where(function ($query) use ($listName): void {
                $query->where('list_name', $listName)
                    ->orWhereRaw('lower(list_name) = ?', [mb_strtolower($listName)]);
            })
            ->orderByRaw('case when environment = ? then 0 else 1 end', [$this->settings->environment()])
            ->orderByRaw('case when list_name = ? then 0 else 1 end', [$listName])
            ->first();

        if ($provider instanceof HostedQuoteList) {
            $this->rememberLoaded($brand, $product, $provider);

            return $provider;
        }

        $fallback = (clone $base)
            ->where('list_name', 'not like', 'field:%')
            ->where('list_name', 'not like', 'diagnostic:%')
            ->where('list_name', $listName)
            ->first();

        if ($fallback instanceof HostedQuoteList) {
            $this->rememberLoaded($brand, $product, $fallback);

            return $fallback;
        }

        $this->cachedLists[$this->listCacheKey($brand, $product, 'name', $listName)] = null;

        return null;
    }

    /**
     * @return array{list_name: string, abi_list_name: string, count: int, abi_count: int, duplicate_abi: int, values: list<array{abi_code: string, abi_description: string, vt: string, vt_code: string, vt_description: string}>}
     */
    public function storeProviderFieldList(Brand $brand, string $product, string $fieldPath, string $xml, ?string $httpStatus): array
    {
        $parsed = $this->parser->parse($xml);
        $list = $parsed['lists'][0] ?? null;
        $items = is_array($list) ? $list['items'] : [];
        $returnedName = is_array($list) && $list['name'] !== '' ? $list['name'] : '';
        $listName = 'field:'.$fieldPath;
        $abiList = is_array($list) ? $list['abi_list_name'] : '';
        $abiCount = 0;
        $seenAbi = [];
        $duplicateAbi = 0;

        foreach ($items as $item) {
            if ($item['abi_code'] === '') {
                continue;
            }

            $abiCount++;
            $seenAbi[$item['abi_code']] = ($seenAbi[$item['abi_code']] ?? 0) + 1;
        }

        foreach ($seenAbi as $count) {
            if ($count > 1) {
                $duplicateAbi++;
            }
        }

        $this->replaceValues($brand, $product, $listName, $fieldPath, $items, [
            'abi_list_name' => $abiList,
            'ogi_list_name' => is_array($list) ? $list['ogi_list_name'] : '',
            'returned_list_name' => $returnedName,
            'field_path' => $fieldPath,
            'http_status' => $httpStatus ?? '',
            'source' => 'field',
        ], 'provider');

        return [
            'list_name' => $returnedName,
            'abi_list_name' => $abiList,
            'count' => count($items),
            'abi_count' => $abiCount,
            'duplicate_abi' => $duplicateAbi,
            'values' => $items,
        ];
    }

    /**
     * Copies a successful diagnostic field lookup into the field-specific mapping.
     * The generic list-name row is not changed.
     *
     * @return array{promoted: bool, count: int, abi_count: int}
     */
    public function promoteDiagnosticFieldList(Brand $brand, string $product, string $fieldPath): array
    {
        $diagnostic = $this->records->lists($brand)
            ->where('ogi_product', $product)
            ->where('list_name', 'diagnostic:'.$fieldPath)
            ->where('field_path', $fieldPath)
            ->where('fetch_status', 'success')
            ->first();

        if (! $diagnostic instanceof HostedQuoteList) {
            return ['promoted' => false, 'count' => 0, 'abi_count' => 0];
        }

        $items = [];
        $abiCount = 0;

        foreach ($diagnostic->values()->where('status', 'active')->orderBy('id')->get() as $value) {
            if (! $value instanceof HostedQuoteValue) {
                continue;
            }

            $abi = (string) $value->abi_code;

            if ($abi !== '') {
                $abiCount++;
            }

            $items[] = [
                'abi_code' => $abi,
                'abi_description' => (string) ($value->abi_description ?? ''),
                'vt' => (string) $value->vt,
                'vt_code' => (string) $value->vt_code,
                'vt_description' => (string) ($value->vt_description ?? ''),
            ];
        }

        $metadata = is_array($diagnostic->metadata) ? $diagnostic->metadata : [];
        $this->replaceValues($brand, $product, 'field:'.$fieldPath, $fieldPath, $items, [
            'abi_list_name' => (string) ($metadata['abi_list_name'] ?? ''),
            'ogi_list_name' => (string) ($metadata['ogi_list_name'] ?? ''),
            'returned_list_name' => (string) ($metadata['returned_list_name'] ?? ''),
            'field_path' => $fieldPath,
            'http_status' => (string) ($metadata['http_status'] ?? ''),
            'source' => 'field',
            'promoted_from' => 'diagnostic',
        ], 'provider');

        return ['promoted' => true, 'count' => count($items), 'abi_count' => $abiCount];
    }

    /**
     * A one-request BrokerReference probe. It is not a production field mapping.
     *
     * @return array{list_name: string, abi_list_name: string, count: int, abi_count: int, duplicate_abi: int, values: list<array{abi_code: string, abi_description: string, vt: string, vt_code: string, vt_description: string}>}
     */
    public function storeDiagnosticFieldList(Brand $brand, string $product, string $fieldPath, string $xml, ?string $httpStatus): array
    {
        $parsed = $this->parser->parse($xml);
        $list = $parsed['lists'][0] ?? null;
        $items = is_array($list) ? $list['items'] : [];
        $returnedName = is_array($list) && $list['name'] !== '' ? $list['name'] : '';
        $abiList = is_array($list) ? $list['abi_list_name'] : '';
        $abiCount = 0;

        foreach ($items as $item) {
            if ($item['abi_code'] !== '') {
                $abiCount++;
            }
        }

        $this->replaceValues($brand, $product, 'diagnostic:'.$fieldPath, $fieldPath, $items, [
            'abi_list_name' => $abiList,
            'ogi_list_name' => is_array($list) ? $list['ogi_list_name'] : '',
            'returned_list_name' => $returnedName,
            'field_path' => $fieldPath,
            'http_status' => $httpStatus ?? '',
            'source' => 'diagnostic',
            'broker_reference_scope' => 'request-override',
        ], 'provider');

        return [
            'list_name' => $returnedName,
            'abi_list_name' => $abiList,
            'count' => count($items),
            'abi_count' => $abiCount,
            'duplicate_abi' => 0,
            'values' => $items,
        ];
    }

    /**
     * @return list<array{vt: string, vt_code: string, vt_description: string, abi_code: string, abi_description: string}>
     */
    public function providerFieldValues(Brand $brand, string $product, string $fieldPath): array
    {
        $list = $this->providerFieldList($brand, $product, $fieldPath);

        if (! $list instanceof HostedQuoteList) {
            return [];
        }

        $rows = [];

        foreach ($this->activeValues($list) as $value) {
            $rows[] = [
                'vt' => (string) $value->vt,
                'vt_code' => (string) $value->vt_code,
                'vt_description' => (string) ($value->vt_description ?? ''),
                'abi_code' => (string) $value->abi_code,
                'abi_description' => (string) ($value->abi_description ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public function providerFieldOptions(Brand $brand, string $product, string $fieldPath): array
    {
        $list = $this->providerFieldList($brand, $product, $fieldPath);

        if (! $list instanceof HostedQuoteList) {
            return [];
        }

        $counts = [];
        $active = $this->activeValues($list);

        foreach ($active as $value) {
            if ($value->abi_code === '') {
                continue;
            }

            $counts[$value->abi_code] = ($counts[$value->abi_code] ?? 0) + 1;
        }

        $options = [];

        foreach ($active->sortBy(function (HostedQuoteValue $value): string {
            $order = ctype_digit($value->vt) ? str_pad($value->vt, 8, '0', STR_PAD_LEFT) : $value->vt;

            return $order.'|'.$value->vt_code;
        }) as $value) {
            if ($value->abi_code === '' || ($counts[$value->abi_code] ?? 0) !== 1) {
                continue;
            }

            $options[$value->abi_code] = $value->vt_description ?: $value->abi_description ?: $value->abi_code;
        }

        return $options;
    }

    /**
     * @return array{vt: string, vt_code: string, vt_description: string, abi_code: string, abi_description: string}|null
     */
    public function providerFieldIdentifiers(Brand $brand, string $product, string $fieldPath, string $abiCode): ?array
    {
        $list = $this->providerFieldList($brand, $product, $fieldPath);

        if (! $list instanceof HostedQuoteList || $abiCode === '') {
            return null;
        }

        $matches = $this->activeValues($list)->where('abi_code', $abiCode);

        if ($matches->count() !== 1) {
            return null;
        }

        $value = $matches->first();

        if (! $value instanceof HostedQuoteValue) {
            return null;
        }

        return [
            'vt' => (string) $value->vt,
            'vt_code' => (string) $value->vt_code,
            'vt_description' => (string) ($value->vt_description ?? ''),
            'abi_code' => (string) $value->abi_code,
            'abi_description' => (string) ($value->abi_description ?? ''),
        ];
    }

    /**
     * @return array{vt: string, vt_code: string, vt_description: string, abi_code: string, abi_description: string}|null
     */
    public function uniqueListDescription(Brand $brand, string $product, string $listName, string $description): ?array
    {
        $list = $this->providerList($brand, $product, $listName);

        if (! $list instanceof HostedQuoteList || $description === '') {
            return null;
        }

        $matches = $this->activeValues($list)->where('vt_description', $description);

        if ($matches->count() !== 1) {
            return null;
        }

        $value = $matches->first();

        if (! $value instanceof HostedQuoteValue || $value->vt_code === '') {
            return null;
        }

        return [
            'vt' => (string) $value->vt,
            'vt_code' => (string) $value->vt_code,
            'vt_description' => (string) ($value->vt_description ?? ''),
            'abi_code' => (string) $value->abi_code,
            'abi_description' => (string) ($value->abi_description ?? ''),
        ];
    }

    /**
     * @return array{vt: string, vt_code: string, vt_description: string, abi_code: string, abi_description: string}|null
     */
    public function uniqueFieldDescription(Brand $brand, string $product, string $fieldPath, string $description): ?array
    {
        $list = $this->providerFieldList($brand, $product, $fieldPath);

        if (! $list instanceof HostedQuoteList || $description === '') {
            return null;
        }

        $matches = $this->activeValues($list)
            ->where('abi_code', '!=', '')
            ->where('vt_description', $description);

        if ($matches->count() !== 1) {
            return null;
        }

        $value = $matches->first();

        if (! $value instanceof HostedQuoteValue) {
            return null;
        }

        return $this->providerFieldIdentifiers($brand, $product, $fieldPath, (string) $value->abi_code);
    }

    public function fieldAffirmativeCode(Brand $brand, string $product, string $fieldPath): ?string
    {
        $list = $this->providerFieldList($brand, $product, $fieldPath);

        if (! $list instanceof HostedQuoteList) {
            return null;
        }

        $matches = $this->activeValues($list)->where('vt_code', 'Y')->where('abi_code', '!=', '');

        if ($matches->count() !== 1) {
            return null;
        }

        $value = $matches->first();

        return $value instanceof HostedQuoteValue ? $value->abi_code : null;
    }

    private function providerFieldList(Brand $brand, string $product, string $fieldPath): ?HostedQuoteList
    {
        $this->ensureCatalogue($brand, $product);

        if ($this->cacheHas($brand, $product, 'field', $fieldPath)) {
            $cached = $this->cachedList($brand, $product, 'field', $fieldPath);

            return $cached instanceof HostedQuoteList ? $cached : null;
        }

        $list = $this->records->lists($brand)
            ->where('ogi_product', $product)
            ->where('list_name', 'field:'.$fieldPath)
            ->where('field_path', $fieldPath)
            ->where('source', 'provider')
            ->where('fetch_status', 'success')
            ->orderByRaw('case when environment = ? then 0 else 1 end', [$this->settings->environment()])
            ->first();

        if (! $list instanceof HostedQuoteList) {
            $this->cachedLists[$this->listCacheKey($brand, $product, 'field', $fieldPath)] = null;

            return null;
        }

        $this->rememberLoaded($brand, $product, $list);

        return $list;
    }

    private function cacheHas(Brand $brand, string $product, string $kind, string $name): bool
    {
        return array_key_exists($this->listCacheKey($brand, $product, $kind, $name), $this->cachedLists);
    }

    private function cachedList(Brand $brand, string $product, string $kind, string $name): ?HostedQuoteList
    {
        $cached = $this->cachedLists[$this->listCacheKey($brand, $product, $kind, $name)] ?? null;

        return $cached instanceof HostedQuoteList ? $cached : null;
    }

    private function listCacheKey(Brand $brand, string $product, string $kind, string $name): string
    {
        return $brand->id.'|'.$product.'|'.$kind.'|'.$name;
    }

    private function ensureCatalogue(Brand $brand, string $product): void
    {
        $loadedKey = $brand->id.'|'.$product;

        if (isset($this->catalogues[$loadedKey])) {
            return;
        }

        $cacheKey = 'open-gi.catalogue.'.(string) Cache::get($this->providerListVersionKey($brand), '1').'.'.hash('sha256', $brand->id.'|'.$product.'|'.$this->settings->environment());
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            $this->hydrateProviderLists($brand, $product, $cached);
            $this->catalogues[$loadedKey] = true;

            return;
        }

        $lists = $this->records->lists($brand)
            ->where('ogi_product', $product)
            ->where('source', 'provider')
            ->where('fetch_status', 'success')
            ->with(['values' => fn ($query) => $query->where('status', 'active')])
            ->get();
        $preferred = $this->settings->environment();
        $chosen = [];

        foreach ($lists as $list) {
            $name = (string) $list->list_name;
            $current = $chosen[$name] ?? null;
            $candidateScore = ($list->environment === $preferred ? 0 : 2);
            $currentScore = $current instanceof HostedQuoteList ? ($current->environment === $preferred ? 0 : 2) : 9;

            if ($candidateScore <= $currentScore) {
                $chosen[$name] = $list;
            }
        }

        $payload = [];

        foreach ($chosen as $list) {
            $this->rememberLoaded($brand, $product, $list);
            $payload[] = [
                'attributes' => $list->getAttributes(),
                'values' => $list->values->map(fn (HostedQuoteValue $value): array => $value->getAttributes())->all(),
            ];
        }

        Cache::put($cacheKey, $payload, now()->addHours(6));
        $this->catalogues[$loadedKey] = true;
    }

    private function providerListVersionKey(Brand $brand): string
    {
        return 'open-gi.provider-lists.version.'.$brand->id;
    }

    /**
     * @param  list<array{attributes?: mixed, values?: mixed}>  $payload
     */
    private function hydrateProviderLists(Brand $brand, string $product, array $payload): void
    {
        foreach ($payload as $row) {
            if (! is_array($row) || ! is_array($row['attributes'] ?? null) || ! is_array($row['values'] ?? null)) {
                continue;
            }

            $list = (new HostedQuoteList)->newFromBuilder($row['attributes']);
            $values = array_values(array_filter(
                $row['values'],
                fn (mixed $attributes): bool => is_array($attributes),
            ));
            $list->setRelation('values', HostedQuoteValue::hydrate($values));
            $this->rememberLoaded($brand, $product, $list);
        }
    }

    private function rememberLoaded(Brand $brand, string $product, HostedQuoteList $list): void
    {
        if (! $list->relationLoaded('values')) {
            $list->load(['values' => fn ($query) => $query->where('status', 'active')]);
        }

        $name = (string) $list->list_name;

        if (! str_starts_with($name, 'field:') && ! str_starts_with($name, 'diagnostic:')) {
            $this->cachedLists[$this->listCacheKey($brand, $product, 'name', $name)] = $list;

            if ($list->source === 'provider' && $list->fetch_status === 'success') {
                $this->cachedLists[$this->listCacheKey($brand, $product, 'name', mb_strtolower($name))] = $list;
            }
        }

        $path = trim((string) $list->field_path);

        if ($path !== '' && str_starts_with($name, 'field:')) {
            $this->cachedLists[$this->listCacheKey($brand, $product, 'field', $path)] = $list;
        }
    }

    /**
     * @return Collection<int, HostedQuoteValue>
     */
    private function activeValues(HostedQuoteList $list): Collection
    {
        if (! $list->relationLoaded('values')) {
            $list->load(['values' => fn ($query) => $query->where('status', 'active')]);
        }

        return $list->values->where('status', 'active')->values();
    }

    private function fixture(string $name): string
    {
        $path = base_path('tests/Fixtures/HostedQuotes/'.$name);
        $contents = file_get_contents($path);

        return is_string($contents) ? $contents : '';
    }
}
