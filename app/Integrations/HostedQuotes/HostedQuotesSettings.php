<?php

namespace App\Integrations\HostedQuotes;

use App\Models\Brand;

class HostedQuotesSettings
{
    /** @var array<string, Brand> */
    private array $storageBrands = [];

    public function externalCallsAuthorised(): bool
    {
        return (bool) config('integrations.providers.hosted_quotes.external_calls_authorised', false);
    }

    /**
     * Diagnostic Motor rating for local development. Production cannot enable it.
     */
    public function uatDiagnosticRatingEnabled(): bool
    {
        if (app()->environment('production') || config('app.env') === 'production') {
            return false;
        }

        if (! app()->environment(['local', 'development', 'testing'])) {
            return false;
        }

        return (bool) config('integrations.providers.hosted_quotes.uat_diagnostic_rating', false);
    }

    public function enumerationRetrievalAuthorised(): bool
    {
        return (bool) config('integrations.providers.hosted_quotes.enumeration_retrieval_authorised', false);
    }

    /**
     * getList, getListNames, getVehicleModels and getVehicleSpecs on the configured service.
     * Quotation submission stays a separate decision.
     */
    public function lookupsAuthorised(): bool
    {
        return $this->addressesMatch()
            && (bool) config('integrations.providers.hosted_quotes.lookups_authorised', true);
    }

    public function homeRatingAuthorised(): bool
    {
        return false;
    }

    public function environment(): string
    {
        $environment = strtolower(trim((string) config('integrations.providers.hosted_quotes.environment', 'live')));

        return $environment === 'uat' ? 'uat' : 'live';
    }

    public function wsdl(): string
    {
        return (string) config('integrations.providers.hosted_quotes.wsdl.'.$this->environment(), '');
    }

    public function endpoint(): string
    {
        return (string) config('integrations.providers.hosted_quotes.endpoint.'.$this->environment(), '');
    }

    /**
     * The WSDL and SOAP endpoint belong to the same selected environment.
     */
    public function addressesMatch(): bool
    {
        $expected = $this->environment() === 'live' ? 'openquote.co.uk' : 'openquote.openecommerce.co.uk';
        $wsdlHost = parse_url($this->wsdl(), PHP_URL_HOST);
        $endpointHost = parse_url($this->endpoint(), PHP_URL_HOST);

        return $wsdlHost === $expected && $endpointHost === $expected;
    }

    /**
     * Live getQuote is a separate decision from selecting the Live service.
     */
    public function liveQuoteSubmissionAuthorised(): bool
    {
        return $this->environment() === 'live'
            && $this->addressesMatch()
            && (bool) config('integrations.providers.hosted_quotes.live_quote_authorised', false);
    }

    public function country(): string
    {
        return (string) config('integrations.providers.hosted_quotes.country', 'UK');
    }

    public function accountKey(Brand $brand): ?string
    {
        $key = config('integrations.providers.hosted_quotes.brands.'.$brand->code.'.account');

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function account(Brand $brand): ?array
    {
        $key = $this->accountKey($brand);

        if ($key === null) {
            return null;
        }

        $account = config('integrations.providers.hosted_quotes.accounts.'.$key);

        return is_array($account) ? $account : null;
    }

    public function storageBrand(Brand $brand): Brand
    {
        if (isset($this->storageBrands[$brand->id])) {
            return $this->storageBrands[$brand->id];
        }

        $account = $this->account($brand);
        $code = is_array($account) ? trim((string) ($account['storage_brand'] ?? '')) : '';

        if ($code === '' || $code === $brand->code) {
            return $this->storageBrands[$brand->id] = $brand;
        }

        $storage = Brand::query()->where('code', $code)->where('status', 'active')->first();

        if (! $storage instanceof Brand) {
            return $brand;
        }

        return $this->storageBrands[$brand->id] = $storage;
    }

    public function requestorId(Brand $brand): string
    {
        return $this->accountValue($brand, 'requestor_id');
    }

    public function brokerReference(Brand $brand): string
    {
        return $this->accountValue($brand, 'broker_reference');
    }

    public function branch(Brand $brand): string
    {
        return $this->accountValue($brand, 'branch');
    }

    public function requestorSetting(Brand $brand): ?string
    {
        $account = $this->account($brand);
        $setting = is_array($account)
            ? ($account['requestor_setting'] ?? null)
            : config('integrations.providers.hosted_quotes.brands.'.$brand->code.'.requestor_setting');

        return is_string($setting) && $setting !== '' ? $setting : null;
    }

    /**
     * The Private Car panel for the active Hosted eQuotes environment.
     * UAT and Live are stored separately. A blank or non-numeric value is omitted.
     */
    public function privateCarSelectList(): string
    {
        return $this->privateCarSelectListFor($this->environment());
    }

    public function privateCarSelectListFor(string $environment): string
    {
        $environment = $environment === 'live' ? 'live' : 'uat';
        $value = trim((string) config('integrations.providers.hosted_quotes.accounts.riviera_group.select_lists.'.$environment, ''));

        if ($value === '' && $environment === 'uat') {
            $value = trim((string) config('integrations.providers.hosted_quotes.accounts.riviera_group.select_list', ''));
        }

        if (preg_match('/^[1-9]\d*$/', $value) !== 1) {
            return '';
        }

        return $value;
    }

    public function fingerprint(Brand $brand): string
    {
        $requestorId = $this->requestorId($brand);

        if ($requestorId === '') {
            return '';
        }

        return hash('sha256', $this->storageBrand($brand)->code.'|'.$requestorId);
    }

    private function accountValue(Brand $brand, string $key): string
    {
        $account = $this->account($brand);

        if ($account !== null) {
            return trim((string) ($account[$key] ?? ''));
        }

        return trim((string) config('integrations.providers.hosted_quotes.brands.'.$brand->code.'.'.$key, ''));
    }
}
