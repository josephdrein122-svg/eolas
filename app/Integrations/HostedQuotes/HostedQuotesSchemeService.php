<?php

namespace App\Integrations\HostedQuotes;

use App\Models\Brand;
use App\Models\HostedQuoteScheme;
use App\Models\Scopes\BrandScope;

class HostedQuotesSchemeService
{
    public function __construct(
        private HostedQuotesResponseParser $parser,
        private HostedQuotesSettings $settings,
        private HostedQuotesAccountRecords $records,
    ) {}

    public function importRecorded(Brand $brand, string $product, string $xml): void
    {
        $parsed = $this->parser->parse($xml);
        $seen = [];

        foreach ($parsed['lists'] as $list) {
            foreach ($list['items'] as $item) {
                $reference = $item['vt_code'];
                if ($reference === '') {
                    continue;
                }

                $seen[] = $reference;
                HostedQuoteScheme::query()->withoutGlobalScope(BrandScope::class)->updateOrCreate(
                    [
                        'brand_id' => $this->records->storageBrandId($brand),
                        'environment' => $this->settings->environment(),
                        'ogi_product' => $product,
                        'country' => $this->settings->country(),
                        'requestor_fingerprint' => $this->settings->fingerprint($brand),
                        'scheme_reference' => $reference,
                    ],
                    [
                        'vt' => $item['vt'] !== '' ? $item['vt'] : null,
                        'description' => $item['vt_description'] !== '' ? $item['vt_description'] : null,
                        'status' => 'active',
                        'last_verified_at' => now(),
                        'metadata' => ['list' => $list['name'], 'source' => 'fixture'],
                    ],
                );
            }
        }

        $this->records->schemes($brand)
            ->where('ogi_product', $product)
            ->whereNotIn('scheme_reference', $seen === [] ? [''] : $seen)
            ->where(function ($query): void {
                $query->whereNull('metadata->source')->orWhere('metadata->source', 'fixture');
            })
            ->update(['status' => 'retired']);
    }

    public function importProvider(Brand $brand, string $product, string $xml): int
    {
        $parsed = $this->parser->parse($xml);
        $seen = [];

        foreach ($parsed['lists'] as $list) {
            foreach ($list['items'] as $item) {
                $reference = $item['vt_code'];
                if ($reference === '') {
                    continue;
                }

                $seen[] = $reference;
                HostedQuoteScheme::query()->withoutGlobalScope(BrandScope::class)->updateOrCreate(
                    [
                        'brand_id' => $this->records->storageBrandId($brand),
                        'environment' => $this->settings->environment(),
                        'ogi_product' => $product,
                        'country' => $this->settings->country(),
                        'requestor_fingerprint' => $this->settings->fingerprint($brand),
                        'scheme_reference' => $reference,
                    ],
                    [
                        'vt' => $item['vt'] !== '' ? $item['vt'] : null,
                        'description' => $item['vt_description'] !== '' ? $item['vt_description'] : null,
                        'status' => 'active',
                        'last_verified_at' => now(),
                        'metadata' => ['list' => $list['name'], 'source' => 'provider'],
                    ],
                );
            }
        }

        if ($seen !== []) {
            $this->records->schemes($brand)
                ->where('ogi_product', $product)
                ->where('metadata->source', 'provider')
                ->whereNotIn('scheme_reference', $seen)
                ->update(['status' => 'retired']);
        }

        return count($seen);
    }
}
