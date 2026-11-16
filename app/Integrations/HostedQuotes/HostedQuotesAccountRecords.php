<?php

namespace App\Integrations\HostedQuotes;

use App\Models\Brand;
use App\Models\HostedQuoteList;
use App\Models\HostedQuoteScheme;
use App\Models\Scopes\BrandScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Provider rows belong to the Hosted eQuotes account, not to each trading brand.
 * Members read and write the storage brand's rows. Another account is not included.
 */
class HostedQuotesAccountRecords
{
    public function __construct(private HostedQuotesSettings $settings) {}

    public function storageBrandId(Brand $brand): string
    {
        return $this->settings->storageBrand($brand)->id;
    }

    /**
     * @return Builder<HostedQuoteList>
     */
    public function lists(Brand $brand): Builder
    {
        return HostedQuoteList::query()
            ->withoutGlobalScope(BrandScope::class)
            ->where('brand_id', $this->storageBrandId($brand))
            ->where('requestor_fingerprint', $this->settings->fingerprint($brand));
    }

    /**
     * @return Builder<HostedQuoteScheme>
     */
    public function schemes(Brand $brand): Builder
    {
        return HostedQuoteScheme::query()
            ->withoutGlobalScope(BrandScope::class)
            ->where('brand_id', $this->storageBrandId($brand))
            ->where('requestor_fingerprint', $this->settings->fingerprint($brand));
    }
}
