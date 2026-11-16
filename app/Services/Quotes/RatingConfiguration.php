<?php

namespace App\Services\Quotes;

use App\Integrations\HostedQuotes\HostedQuotesRatingAdapter;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Integrations\Nvt\PrivateCarNvtMapper;
use App\Models\Brand;
use App\Models\Product;
use App\Services\Commercial\BrandProductChannels;
use App\Services\Motor\PrivateCarProvider;
use Illuminate\Support\Facades\DB;

/**
 * Reads the broker and product settings that decide which rating provider may be used.
 * It does not invent a product code and it does not call an insurer.
 */
class RatingConfiguration
{
    public function __construct(
        private BrandProductChannels $channels,
        private HostedQuotesRatingAdapter $hostedQuotes,
        private HostedQuotesSettings $hostedQuotesSettings,
        private PrivateCarProvider $privateCar,
        private PrivateCarNvtMapper $privateCarNvt,
    ) {}

    /**
     * @return array{provider: string, state: string, detail: string, blockers: list<string>, settings: array<string, mixed>}
     */
    public function forProduct(Brand $brand, string $productCode): array
    {
        $product = Product::query()->where('code', $productCode)->first();
        $offered = $product instanceof Product && DB::table('brand_product')
            ->where('brand_id', $brand->id)
            ->where('product_id', $product->id)
            ->where('is_active', true)
            ->exists();
        $settings = $product instanceof Product ? $this->channels->present($brand, $product) : $this->channels->blank();

        if (! $offered) {
            return $this->result(
                'Not configured',
                'broker_not_authorised',
                'This broker is not authorised for this product. No request is sent.',
                ['This broker is not authorised for this product.'],
                $settings,
            );
        }

        return match ($productCode) {
            'taxi' => $this->taxi($settings),
            'private_car' => $this->privateCarProduct($brand, $settings),
            'home' => $this->home($brand, $settings),
            'gap', 'wedding' => $this->result(
                'Riviera quotation site',
                'not_internal',
                'This product is still priced outside Eòlas. No internal rating request is sent.',
                [],
                $settings,
            ),
            default => $this->result(
                'Not configured',
                'unavailable',
                'No verified rating integration is configured for this product. No request is sent.',
                ['No verified rating integration is configured for this product.'],
                $settings,
            ),
        };
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{provider: string, state: string, detail: string, blockers: list<string>, settings: array<string, mixed>}
     */
    private function taxi(array $settings): array
    {
        if ($settings['provider'] !== '' && strcasecmp((string) $settings['provider'], 'NVT') !== 0) {
            return $this->result(
                (string) $settings['provider'],
                'mapping_incomplete',
                'The recorded provider is not the verified Taxi adapter NVT. No request is sent.',
                ['The recorded provider is not the verified Taxi adapter NVT.'],
                $settings,
            );
        }

        if ($settings['product_code'] !== '' && $settings['product_code'] !== 'TX') {
            return $this->result(
                'NVT',
                'mapping_incomplete',
                'The recorded product code is not the confirmed Taxi code TX. It is not sent.',
                ['The recorded product code is not the confirmed Taxi code TX.'],
                $settings,
            );
        }

        if (! (bool) config('integrations.providers.nvt.enabled', false)) {
            return $this->result('NVT', 'rating_disabled', 'NVT is switched off. No request is sent.', ['NVT is switched off.'], $settings);
        }

        $live = (string) config('integrations.providers.nvt.environment') === 'live';
        $environment = (string) $settings['environment'];

        if ($environment === 'production' && ! $live) {
            return $this->result('NVT', 'rating_disabled', 'The broker is set to production, but the NVT environment is not live. No request is sent.', ['The broker is set to production, but the NVT environment is not live.'], $settings);
        }

        if ($environment === 'uat' && $live) {
            return $this->result('NVT', 'rating_disabled', 'The broker is set to UAT, but the NVT environment is live. No request is sent.', ['The broker is set to UAT, but the NVT environment is live.'], $settings);
        }

        $blockers = [];
        $endpointKey = $live ? 'live' : 'uat';

        if ((string) config('integrations.providers.nvt.endpoints.'.$endpointKey.'.quote') === '') {
            $blockers[] = 'The NVT quote endpoint is not configured.';
        }

        if ((string) config('integrations.providers.nvt.username') === '' || (string) config('integrations.providers.nvt.password') === '') {
            $blockers[] = 'NVT credentials are not configured. The secret is not shown.';
        }

        if ($blockers !== []) {
            return $this->result('NVT', 'mapping_incomplete', 'Provider mapping incomplete. '.implode(' ', $blockers).' No request is sent.', $blockers, $settings);
        }

        if (! (bool) config('integrations.providers.nvt.quote_authorised', false)) {
            return $this->result('NVT', 'rating_disabled', 'Quotation submission is not authorised. No request is sent.', ['Quotation submission is not authorised.'], $settings);
        }

        return $this->result(
            'NVT',
            'configured',
            'Taxi uses the confirmed NVT product TX. A request can be sent when the risk is complete.',
            [],
            $settings,
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{provider: string, state: string, detail: string, blockers: list<string>, settings: array<string, mixed>}
     */
    private function privateCarProduct(Brand $brand, array $settings): array
    {
        if ($this->privateCar->rating($brand) === 'unconfigured') {
            return $this->result(
                'Not configured',
                'unavailable',
                'Private Car rating is not configured for this branch. No quotation request is sent.',
                ['Private Car rating is not configured for this branch.'],
                $settings,
            );
        }

        if ($this->privateCar->rating($brand) === 'nvt' && ! $this->privateCar->ratingEnabled($brand)) {
            return $this->result(
                'NVT',
                'rating_disabled',
                'This branch uses NVT for Private Car. Rating is not available yet. No quotation request is sent.',
                ['NVT Private Car rating is not available for this branch.'],
                $settings,
            );
        }

        if ($this->privateCar->usesNvtRating($brand)) {
            $gaps = $this->privateCarNvt->configurationGaps();

            return $this->result(
                'NVT',
                $gaps === [] ? 'configured' : 'mapping_incomplete',
                $gaps === []
                    ? 'This branch uses NVT for Private Car. A request can be sent when the saved risk has the required codes.'
                    : 'This branch uses NVT for Private Car. The product, vehicle type, source and account activation are not confirmed. No quotation request is sent.',
                $gaps,
                $settings,
            );
        }

        $motor = $this->hostedQuotes->motor($brand);
        $provider = $settings['provider'] !== '' ? (string) $settings['provider'] : 'Open GI Hosted eQuotes';

        if ($settings['provider'] !== '' && ! str_contains(strtolower((string) $settings['provider']), 'open gi')) {
            array_unshift($motor['blockers'], 'The recorded provider is not Open GI Hosted eQuotes. Private Car is not sent there, and it is not sent to NVT.');
        }

        $live = $this->hostedQuotesSettings->environment() === 'live'
            && $this->hostedQuotesSettings->addressesMatch()
            && $this->hostedQuotesSettings->privateCarSelectList() !== '';

        return $this->result(
            $provider,
            $live ? 'ready_to_rate' : 'mapping_incomplete',
            $live
                ? 'Private Car uses Live Open GI. An authorised Get Quote sends the saved quotation. Saving does not send a request.'
                : 'The form can be complete while rating stays closed. Private Car is prepared for Open GI Hosted eQuotes Motor. No quotation request is sent.',
            $motor['blockers'],
            $settings,
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{provider: string, state: string, detail: string, blockers: list<string>, settings: array<string, mixed>}
     */
    private function home(Brand $brand, array $settings): array
    {
        $blockers = $this->hostedQuotes->blockers($brand);

        if ($settings['provider'] === '') {
            array_unshift($blockers, 'No rating provider is recorded for this broker and Home.');

            return $this->result(
                'Not configured',
                'provider_not_configured',
                'No rating provider is recorded for this broker and Home. The Open GI HostedQuotes inner documents are not verified, so no HostedQuotes request is sent.',
                $blockers,
                $settings,
            );
        }

        array_unshift($blockers, 'The inner requestXML and riskXML documents are not verified.');

        return $this->result(
            (string) $settings['provider'],
            'mapping_incomplete',
            'The recorded Home provider cannot be used yet. The inner requestXML and riskXML documents are not verified, so no HostedQuotes request is sent.',
            $blockers,
            $settings,
        );
    }

    /**
     * @param  list<string>  $blockers
     * @param  array<string, mixed>  $settings
     * @return array{provider: string, state: string, detail: string, blockers: list<string>, settings: array<string, mixed>}
     */
    private function result(string $provider, string $state, string $detail, array $blockers, array $settings): array
    {
        return [
            'provider' => $provider,
            'state' => $state,
            'detail' => $detail,
            'blockers' => $blockers,
            'settings' => $settings,
        ];
    }
}
