<?php

namespace App\Services\Commercial;

use App\Models\Brand;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

/**
 * Per-broker product settings. Reading or saving them does not call an insurer.
 * Aggregator traffic, online purchase and submission authorisation stay off.
 */
class BrandProductChannels
{
    /**
     * @return list<string>
     */
    public function agentIds(string $brandId): array
    {
        return DB::table('brand_product')
            ->where('brand_id', $brandId)
            ->where('is_active', true)
            ->get(['product_id', 'settings'])
            ->filter(function (object $row): bool {
                $settings = $this->decode($row->settings ?? null);

                if (! array_key_exists('internal_agent', $settings)) {
                    return true;
                }

                return (bool) $settings['internal_agent'];
            })
            ->pluck('product_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();
    }

    public function allowsPublicQuote(Brand $brand, string $productCode): bool
    {
        $row = DB::table('brand_product')
            ->join('products', 'products.id', '=', 'brand_product.product_id')
            ->where('brand_product.brand_id', $brand->id)
            ->where('products.code', $productCode)
            ->first(['brand_product.is_active', 'brand_product.settings']);

        if ($row === null || ! (bool) $row->is_active) {
            return false;
        }

        $settings = $this->decode($row->settings ?? null);

        if (! array_key_exists('public_quote', $settings)) {
            return true;
        }

        return (bool) $settings['public_quote'];
    }

    /**
     * @return array<string, mixed>
     */
    public function blank(): array
    {
        return $this->shape([]);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Brand $brand, Product $product): array
    {
        $row = DB::table('brand_product')
            ->where('brand_id', $brand->id)
            ->where('product_id', $product->id)
            ->first('settings');

        return $this->shape($this->decode($row->settings ?? null), $product);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function store(Brand $brand, Product $product, array $input): void
    {
        $settings = $this->shape([
            'public_quote' => (bool) ($input['public_quote'] ?? false),
            'internal_agent' => (bool) ($input['internal_agent'] ?? false),
            'provider' => $input['provider'] ?? null,
            'branch' => $input['branch'] ?? null,
            'scheme' => $input['scheme'] ?? null,
            'product_code' => $input['product_code'] ?? null,
            'insurer_panel' => $input['insurer_panel'] ?? null,
            'intermediary' => $input['intermediary'] ?? null,
            'credentials_reference' => $input['credentials_reference'] ?? null,
            'distribution_channel' => $input['distribution_channel'] ?? null,
            'rating_enabled' => (bool) ($input['rating_enabled'] ?? false),
            'environment' => $input['environment'] ?? null,
            'effective_from' => $input['effective_from'] ?? null,
            'effective_until' => $input['effective_until'] ?? null,
            'instructions' => $input['instructions'] ?? null,
        ], $product);
        $settings['public_quote'] = (bool) ($input['public_quote'] ?? false);
        $settings['internal_agent'] = (bool) ($input['internal_agent'] ?? false);
        $settings['rating_enabled'] = (bool) ($input['rating_enabled'] ?? false);

        DB::table('brand_product')
            ->where('brand_id', $brand->id)
            ->where('product_id', $product->id)
            ->update(['settings' => json_encode($settings)]);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function shape(array $settings, ?Product $product = null): array
    {
        $publicDefault = $product instanceof Product && in_array($product->code, ['taxi', 'private_car', 'home'], true);
        $channel = $this->text($settings['distribution_channel'] ?? null, 20);
        $environment = $this->text($settings['environment'] ?? null, 20);

        return [
            'public_quote' => array_key_exists('public_quote', $settings) ? (bool) $settings['public_quote'] : $publicDefault,
            'internal_agent' => array_key_exists('internal_agent', $settings) ? (bool) $settings['internal_agent'] : true,
            'aggregator' => false,
            'rating_authorised' => false,
            'purchase_online' => false,
            'rating_enabled' => (bool) ($settings['rating_enabled'] ?? false),
            'provider' => $this->text($settings['provider'] ?? null, 80),
            'branch' => $this->text($settings['branch'] ?? null, 80),
            'scheme' => $this->text($settings['scheme'] ?? null, 80),
            'product_code' => $this->text($settings['product_code'] ?? null, 40),
            'insurer_panel' => $this->text($settings['insurer_panel'] ?? null, 160),
            'intermediary' => $this->text($settings['intermediary'] ?? null, 80),
            'credentials_reference' => $this->text($settings['credentials_reference'] ?? null, 80),
            'distribution_channel' => in_array($channel, ['public', 'internal', 'both'], true) ? $channel : '',
            'environment' => in_array($environment, ['uat', 'production'], true) ? $environment : '',
            'effective_from' => $this->date($settings['effective_from'] ?? null),
            'effective_until' => $this->date($settings['effective_until'] ?? null),
            'instructions' => $this->text($settings['instructions'] ?? null, 500),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(mixed $settings): array
    {
        if (is_array($settings)) {
            return $settings;
        }

        if (! is_string($settings) || $settings === '') {
            return [];
        }

        $decoded = json_decode($settings, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function text(mixed $value, int $max): string
    {
        $text = trim((string) $value);

        return mb_substr($text, 0, $max);
    }

    private function date(mixed $value): string
    {
        $text = trim((string) $value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) !== 1) {
            return '';
        }

        return $text;
    }
}
