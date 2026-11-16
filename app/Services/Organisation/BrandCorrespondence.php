<?php

namespace App\Services\Organisation;

use App\Models\Brand;

/**
 * Customer-facing identity for letters and email drafts.
 * Unconfirmed contact fields are omitted rather than presented as official.
 */
class BrandCorrespondence
{
    public function signature(Brand $brand): string
    {
        if (! $this->confirmed($brand)) {
            return $brand->name;
        }

        $brand->loadMissing('legalEntity');
        $address = trim(implode(', ', array_filter([
            $brand->address_line_1,
            $brand->address_line_2,
            $brand->city,
            $brand->postcode,
        ])));

        $lines = array_filter([
            $brand->name,
            $brand->email,
            $brand->phone,
            $address !== '' ? $address : null,
            $brand->legalEntity?->fca_number,
        ]);

        return implode("\n", $lines);
    }

    public function confirmed(Brand $brand): bool
    {
        $setting = $brand->settings()->where('key', 'official_details')->first();

        return ($setting->value['status'] ?? '') === 'confirmed';
    }
}
