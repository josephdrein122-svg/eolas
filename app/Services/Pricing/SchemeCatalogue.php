<?php

namespace App\Services\Pricing;

use App\Integrations\HostedQuotes\HostedQuotesAccountRecords;
use App\Models\Brand;
use App\Models\BrokerSchemeAudit;
use App\Models\BrokerSchemeControl;
use App\Models\HostedQuoteScheme;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteOption;
use App\Models\ProviderScheme;
use App\Models\ProviderSchemeSync;
use App\Models\Scopes\BrandScope;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * Builds a brand's scheme catalogue from records Eòlas already holds.
 * It does not call NVT or Open GI, and it does not change a stored premium.
 */
class SchemeCatalogue
{
    public function __construct(private HostedQuotesAccountRecords $hostedQuotes) {}

    /**
     * @return array<string, mixed>
     */
    public function sources(Brand $brand): array
    {
        $privateCar = config('integrations.private_car.brands.'.$brand->code.'.rating_provider');

        return [
            'exhaustive' => false,
            'nvt' => [
                'connected' => in_array($brand->code, ['RIV', 'G2I'], true),
                'directory' => false,
                'note' => 'NVT exposes NewBusinessQuote and getEnumerationAPI. No insurer or scheme directory operation is configured. Scheme identifiers are read from stored quotation responses only.',
            ],
            'open_gi' => [
                'connected' => $privateCar === 'open_gi',
                'directory' => false,
                'note' => 'Open GI getSchemes is documented and has not been authorised, so it is not called. Stored scheme rows are used only for a brand whose private car rating provider is Open GI.',
            ],
            'direct' => [
                'connected' => true,
                'directory' => false,
                'note' => 'Direct underwriters come from this brand’s insurer matrix. That matrix is not an API panel.',
            ],
        ];
    }

    /**
     * @return array{new: int, changed: int, unchanged: int, scanned: int}
     */
    public function sync(Brand $brand, ?User $user): array
    {
        $found = [];
        $scanned = 0;

        InsurerQuoteOption::query()
            ->with(['quoteVersion.quotation.product', 'insurer'])
            ->whereHas('quoteVersion.quotation', function ($query) use ($brand): void {
                $query->withoutGlobalScope(BrandScope::class)->where('brand_id', $brand->id);
            })
            ->orderBy('id')
            ->chunkById(200, function ($options) use (&$found, &$scanned): void {
                foreach ($options as $option) {
                    if (! $option instanceof InsurerQuoteOption) {
                        continue;
                    }

                    $scanned++;
                    $row = $this->fromQuote($option);

                    if ($row === null) {
                        continue;
                    }

                    if (isset($found[$row['provider_key']])) {
                        $found[$row['provider_key']]['seen_count']++;

                        continue;
                    }

                    $found[$row['provider_key']] = $row;
                }
            });

        if (config('integrations.private_car.brands.'.$brand->code.'.rating_provider') === 'open_gi') {
            foreach ($this->hostedQuotes->schemes($brand)->orderBy('id')->get() as $scheme) {
                if (! $scheme instanceof HostedQuoteScheme || ! filled($scheme->scheme_reference)) {
                    continue;
                }

                $row = $this->identity(
                    'open_gi',
                    (string) ($scheme->ogi_product ?: 'Motor'),
                    null,
                    (string) $scheme->scheme_reference,
                    filled($scheme->description) ? (string) $scheme->description : (string) $scheme->scheme_reference,
                    $scheme->last_verified_at !== null ? 'verified' : 'discovered',
                    'Stored Open GI scheme list',
                    ['hosted_quote_scheme_id' => $scheme->id, 'vt' => $scheme->vt],
                );
                $found[$row['provider_key']] = $row;
            }
        }

        InsurerMatrixEntry::query()
            ->withoutGlobalScope(BrandScope::class)
            ->where('brand_id', $brand->id)
            ->orderBy('id')
            ->each(function (InsurerMatrixEntry $entry) use (&$found): void {
                $code = filled($entry->email_code) ? (string) $entry->email_code : (string) ($entry->source_key ?: $entry->id);
                $name = filled($entry->scheme_label) ? (string) $entry->scheme_label : (string) $entry->name;
                $row = $this->identity(
                    'direct',
                    (string) ($entry->product_code ?: 'unspecified'),
                    filled($entry->insurer_label) ? (string) $entry->insurer_label : null,
                    $code,
                    $name,
                    'verified',
                    'Direct underwriter matrix',
                    ['insurer_matrix_entry_id' => $entry->id, 'source_key' => $entry->source_key],
                );
                $found[$row['provider_key']] = $row;
            });

        $counts = ['new' => 0, 'changed' => 0, 'unchanged' => 0];

        foreach ($found as $row) {
            $counts[$this->remember($brand, $row, $user)]++;
        }

        ProviderSchemeSync::query()->create([
            'brand_id' => $brand->id,
            'user_id' => $user?->id,
            'new_count' => $counts['new'],
            'changed_count' => $counts['changed'],
            'unchanged_count' => $counts['unchanged'],
            'scanned_results' => $scanned,
            'summary' => [
                'sources' => $this->sources($brand),
                'removed' => 0,
                'removal_note' => 'A scheme missing from this scan is kept. A quotation response is not the full insurer panel.',
            ],
        ]);

        return [
            'new' => $counts['new'],
            'changed' => $counts['changed'],
            'unchanged' => $counts['unchanged'],
            'scanned' => $scanned,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(ProviderScheme $scheme, array $input, User $user): void
    {
        $control = $scheme->control()->firstOrFail();
        $before = $control->snapshot();
        $basis = $input['adjustment_basis'];
        $value = $input['adjustment_direction'] === 'none'
            ? '0.00'
            : ($basis === 'percent'
                ? (string) \Brick\Math\BigDecimal::of((string) $input['adjustment_value'])->toScale(2, \Brick\Math\RoundingMode::HalfUp)
                : Money::of($input['adjustment_value']));

        $control->fill([
            'active' => (bool) $input['active'],
            'new_business' => (bool) $input['new_business'],
            'renewals' => (bool) $input['renewals'],
            'agent_available' => (bool) $input['agent_available'],
            'customer_available' => (bool) $input['customer_available'],
            'referral_only' => (bool) $input['referral_only'],
            'adjustment_direction' => $input['adjustment_direction'],
            'adjustment_basis' => $basis,
            'adjustment_value' => $value,
            'adjustment_status' => $input['adjustment_direction'] === 'none' ? 'draft' : ($input['adjustment_status'] ?? 'draft'),
            'funding_source' => filled($input['funding_source'] ?? null) ? $input['funding_source'] : null,
            'permitted_limit' => filled($input['permitted_limit'] ?? null) ? Money::of($input['permitted_limit']) : null,
            'approved_by' => ($input['adjustment_status'] ?? 'draft') === 'active' && $input['adjustment_direction'] !== 'none' ? $user->id : null,
            'approved_at' => ($input['adjustment_status'] ?? 'draft') === 'active' && $input['adjustment_direction'] !== 'none' ? now() : null,
            'notes' => filled($input['notes'] ?? null) ? $input['notes'] : null,
            'effective_from' => $input['effective_from'] ?? null,
            'effective_until' => $input['effective_until'] ?? null,
            'updated_by' => $user->id,
        ])->save();

        if ($scheme->discovery_status !== $input['discovery_status']) {
            $scheme->discovery_status = $input['discovery_status'];
            $scheme->save();
        }

        $after = $control->fresh()->snapshot();

        if ($before === $after) {
            return;
        }

        BrokerSchemeAudit::query()->create([
            'brand_id' => $scheme->brand_id,
            'provider_scheme_id' => $scheme->id,
            'user_id' => $user->id,
            'action' => 'updated',
            'summary' => $user->name.' changed '.$scheme->label().' on '.now()->timezone('Europe/London')->format('d/m/Y H:i').'.',
            'before' => $before,
            'after' => $after,
        ]);
    }

    public function providerKey(string $provider, string $product, ?string $insurer, ?string $schemeCode, ?string $schemeName): string
    {
        return hash('sha256', implode('|', [
            $provider,
            mb_strtolower($product),
            mb_strtolower(trim((string) $insurer)),
            mb_strtolower(trim((string) $schemeCode)),
            mb_strtolower(trim((string) $schemeName)),
        ]));
    }

    public function keyForQuote(InsurerQuoteOption $option): ?string
    {
        $provider = (string) $option->provider;

        if (! in_array($provider, ['nvt', 'open_gi', 'direct'], true)) {
            return null;
        }

        $option->loadMissing('quoteVersion.quotation.product', 'insurer');
        $response = is_array($option->response_data) ? $option->response_data : [];
        $insurer = trim((string) ($response['insurer_name'] ?? $option->insurer?->name ?? ''));
        $schemeName = trim((string) ($response['scheme'] ?? ''));
        $schemeCode = trim((string) ($response['scheme_id'] ?? ''));

        if ($schemeCode === '') {
            $schemeCode = $schemeName;
        }

        if ($insurer === '' && $schemeCode === '') {
            return null;
        }

        if (in_array(mb_strtolower($insurer), ['nvt', 'unknown insurer'], true) && $schemeCode === '') {
            return null;
        }

        $product = $option->quoteVersion?->quotation?->product?->code;

        return $this->providerKey(
            $provider,
            is_string($product) && $product !== '' ? $product : 'unspecified',
            $insurer !== '' ? $insurer : null,
            $schemeCode !== '' ? $schemeCode : null,
            $schemeName !== '' ? $schemeName : null,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fromQuote(InsurerQuoteOption $option): ?array
    {
        if (! in_array($option->provider, ['nvt', 'open_gi'], true)) {
            return null;
        }

        $response = is_array($option->response_data) ? $option->response_data : [];
        $insurer = trim((string) ($response['insurer_name'] ?? $option->insurer?->name ?? ''));
        $schemeName = trim((string) ($response['scheme'] ?? ''));
        $schemeCode = trim((string) ($response['scheme_id'] ?? ''));

        if ($schemeCode === '') {
            $schemeCode = $schemeName;
        }

        if ($insurer === '' && $schemeCode === '') {
            return null;
        }

        if (in_array(mb_strtolower($insurer), ['nvt', 'unknown insurer'], true) && $schemeCode === '') {
            return null;
        }

        $product = $option->quoteVersion?->quotation?->product?->code;

        return $this->identity(
            (string) $option->provider,
            is_string($product) && $product !== '' ? $product : 'unspecified',
            $insurer !== '' ? $insurer : null,
            $schemeCode !== '' ? $schemeCode : null,
            $schemeName !== '' ? $schemeName : null,
            'discovered',
            $option->provider === 'nvt' ? 'Stored NVT quotation response' : 'Stored Open GI quotation response',
            ['quote_option_id' => $option->id],
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function identity(
        string $provider,
        string $product,
        ?string $insurer,
        ?string $schemeCode,
        ?string $schemeName,
        string $status,
        string $source,
        array $metadata,
    ): array {
        $key = $this->providerKey($provider, $product, $insurer, $schemeCode, $schemeName);

        return [
            'provider' => $provider,
            'product_code' => $product,
            'insurer_name' => $insurer,
            'scheme_code' => $schemeCode,
            'scheme_name' => $schemeName,
            'provider_key' => $key,
            'discovery_status' => $status,
            'source_label' => $source,
            'metadata' => $metadata,
            'seen_count' => 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function remember(Brand $brand, array $row, ?User $user): string
    {
        $existing = ProviderScheme::query()
            ->withoutGlobalScope(BrandScope::class)
            ->where('brand_id', $brand->id)
            ->where('provider_key', $row['provider_key'])
            ->first();
        $now = Carbon::now();

        if (! $existing instanceof ProviderScheme) {
            $scheme = ProviderScheme::query()->create([
                ...$row,
                'brand_id' => $brand->id,
                'exhaustive' => false,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
            ]);
            BrokerSchemeControl::query()->create([
                'brand_id' => $brand->id,
                'provider_scheme_id' => $scheme->id,
                'updated_by' => $user?->id,
            ]);
            BrokerSchemeAudit::query()->create([
                'brand_id' => $brand->id,
                'provider_scheme_id' => $scheme->id,
                'user_id' => $user?->id,
                'action' => 'discovered',
                'summary' => ($user?->name ?? 'Eòlas').' recorded '.$scheme->label().' from '.$scheme->source_label.'.',
                'after' => [
                    'provider' => $scheme->provider,
                    'product_code' => $scheme->product_code,
                    'insurer_name' => $scheme->insurer_name,
                    'scheme_code' => $scheme->scheme_code,
                    'discovery_status' => $scheme->discovery_status,
                ],
            ]);

            return 'new';
        }

        $changed = $existing->insurer_name !== $row['insurer_name']
            || $existing->scheme_code !== $row['scheme_code']
            || $existing->scheme_name !== $row['scheme_name']
            || $existing->source_label !== $row['source_label'];
        $before = [
            'insurer_name' => $existing->insurer_name,
            'scheme_code' => $existing->scheme_code,
            'scheme_name' => $existing->scheme_name,
            'source_label' => $existing->source_label,
        ];

        $existing->fill([
            'insurer_name' => $row['insurer_name'],
            'scheme_code' => $row['scheme_code'],
            'scheme_name' => $row['scheme_name'],
            'source_label' => $row['source_label'],
            'seen_count' => $row['seen_count'],
            'last_seen_at' => $now,
            'metadata' => $row['metadata'],
        ]);

        if ($existing->discovery_status === 'discovered' && $row['discovery_status'] === 'verified') {
            $existing->discovery_status = 'verified';
            $changed = true;
        }

        $existing->save();

        if ($changed) {
            BrokerSchemeAudit::query()->create([
                'brand_id' => $brand->id,
                'provider_scheme_id' => $existing->id,
                'user_id' => $user?->id,
                'action' => 'changed',
                'summary' => ($user?->name ?? 'Eòlas').' updated the stored identity for '.$existing->label().'.',
                'before' => $before,
                'after' => [
                    'insurer_name' => $existing->insurer_name,
                    'scheme_code' => $existing->scheme_code,
                    'scheme_name' => $existing->scheme_name,
                    'source_label' => $existing->source_label,
                ],
            ]);
        }

        return $changed ? 'changed' : 'unchanged';
    }
}
