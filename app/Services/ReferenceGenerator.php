<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\ReferenceSequence;
use Illuminate\Support\Facades\DB;

class ReferenceGenerator
{
    public function next(Brand $brand, string $type, string $prefix): string
    {
        return DB::transaction(function () use ($brand, $type, $prefix): string {
            $sequence = ReferenceSequence::query()
                ->where('brand_id', $brand->id)
                ->where('type', $type)
                ->lockForUpdate()
                ->first();

            if (! $sequence) {
                $sequence = ReferenceSequence::query()->create([
                    'brand_id' => $brand->id,
                    'type' => $type,
                    'current' => 0,
                ]);

                $sequence = ReferenceSequence::query()->whereKey($sequence->id)->lockForUpdate()->firstOrFail();
            }

            $sequence->current++;
            $sequence->save();

            return sprintf('%s-%s-%06d', $prefix, $this->codeFor($brand, $type), $sequence->current);
        });
    }

    private function codeFor(Brand $brand, string $type): string
    {
        if (! in_array($type, ['quotation', 'quote'], true)) {
            return $brand->code;
        }

        $setting = $brand->settings()->where('key', 'quotation_reference_prefix')->first();
        $configured = strtoupper((string) ($setting->value['prefix'] ?? ''));

        return preg_match('/^[A-Z0-9]{2,6}$/', $configured) === 1 ? $configured : $brand->code;
    }
}
