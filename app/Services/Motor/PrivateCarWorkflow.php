<?php

namespace App\Services\Motor;

use App\Models\Brand;
use App\Models\Quotation;
use Illuminate\Support\Facades\Cache;

/**
 * All Sport keeps the specialist underwriter panel. Got 2 Insure sells online.
 * Neither mode calls an insurer.
 */
class PrivateCarWorkflow
{
    /** @var array<string, string> */
    private array $modes = [];

    public function mode(Brand $brand): string
    {
        if (isset($this->modes[$brand->id])) {
            return $this->modes[$brand->id];
        }

        return $this->modes[$brand->id] = Cache::remember(
            'private-car.workflow.'.$brand->id,
            now()->addMinutes(10),
            function () use ($brand): string {
                $setting = $brand->settings()->where('key', 'private_car_workflow')->first();
                $mode = is_array($setting?->value) ? (string) ($setting->value['mode'] ?? '') : '';

                return $mode === 'online' ? 'online' : 'underwriter_panel';
            },
        );
    }

    public function usesUnderwriterPanel(Quotation $quotation): bool
    {
        $quotation->loadMissing('brand');

        return $quotation->product?->code === 'private_car'
            && $quotation->brand instanceof Brand
            && $this->mode($quotation->brand) === 'underwriter_panel';
    }
}
