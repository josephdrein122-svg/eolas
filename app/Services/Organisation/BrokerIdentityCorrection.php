<?php

namespace App\Services\Organisation;

use App\Models\Brand;
use App\Models\BrandSetting;
use App\Models\LegalEntity;

/**
 * Renames the demonstration Harbour Cover placeholder to All Sport Insurance.
 * It matches the seeded company number and brand code, and leaves every other
 * legal entity, including one that merely uses a similar name, unchanged.
 */
class BrokerIdentityCorrection
{
    public const COMPANY_NUMBER = '99999902';

    public const BRAND_CODE = 'HBR';

    public function apply(): void
    {
        LegalEntity::query()
            ->where('company_number', self::COMPANY_NUMBER)
            ->where('name', 'Harbour Cover Limited')
            ->update(['name' => 'All Sport Insurance']);

        $brand = Brand::query()
            ->where('code', self::BRAND_CODE)
            ->where('name', 'Harbour Cover')
            ->first();

        if ($brand === null) {
            $this->ensureNotice(Brand::query()->where('code', self::BRAND_CODE)->where('name', 'All Sport Insurance')->first());

            return;
        }

        $brand->forceFill([
            'name' => 'All Sport Insurance',
            'slug' => 'all-sport-insurance',
        ])->save();

        $this->ensureNotice($brand);
    }

    public function reverse(): void
    {
        LegalEntity::query()
            ->where('company_number', self::COMPANY_NUMBER)
            ->where('name', 'All Sport Insurance')
            ->update(['name' => 'Harbour Cover Limited']);

        Brand::query()
            ->where('code', self::BRAND_CODE)
            ->where('name', 'All Sport Insurance')
            ->update([
                'name' => 'Harbour Cover',
                'slug' => 'harbour-cover',
            ]);
    }

    private function ensureNotice(?Brand $brand): void
    {
        if ($brand === null) {
            return;
        }

        $footer = BrandSetting::query()->where('brand_id', $brand->id)->where('key', 'document_footer')->first();
        $text = is_array($footer?->value) ? (string) ($footer->value['text'] ?? '') : '';

        if ($footer === null || str_contains($text, 'Harbour Cover')) {
            BrandSetting::query()->updateOrCreate(
                ['brand_id' => $brand->id, 'key' => 'document_footer'],
                ['value' => ['text' => 'All Sport Insurance is a separate demonstration brand and does not share Riviera customers. Official FCA, address, telephone, email and logo details have not been supplied.']],
            );
        }

        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $brand->id, 'key' => 'official_details'],
            ['value' => [
                'status' => 'unconfirmed',
                'text' => 'Official FCA number, address, telephone, email and logo have not been supplied. The contact fields stored on this brand are the previous demonstration placeholders and are not All Sport Insurance\'s official details.',
            ]],
        );
    }
}
