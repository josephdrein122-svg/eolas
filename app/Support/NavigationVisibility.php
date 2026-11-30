<?php

namespace App\Support;

use App\Models\Brand;
use App\Models\BrandSetting;
use Illuminate\Support\Facades\Cache;

class NavigationVisibility
{
    /**
     * Routes hidden until a super administrator shows them.
     *
     * @return list<string>
     */
    public function hidden(?Brand $brand): array
    {
        if (! $brand instanceof Brand) {
            return ['policies.index'];
        }

        return Cache::remember('navigation.hidden.'.$brand->id, now()->addMinutes(10), function () use ($brand): array {
            $setting = BrandSetting::query()
                ->where('brand_id', $brand->id)
                ->where('key', 'navigation_hidden')
                ->first();

            if (! $setting instanceof BrandSetting) {
                return ['policies.index'];
            }

            $routes = $setting->value['routes'] ?? [];

            return array_values(array_filter(
                is_array($routes) ? $routes : [],
                fn (mixed $route): bool => is_string($route) && $route !== '',
            ));
        });
    }

    public function forget(Brand|string $brand): void
    {
        $brandId = $brand instanceof Brand ? $brand->getKey() : $brand;
        Cache::forget('navigation.hidden.'.$brandId);
    }

    /**
     * @return list<array{label: string, route: string, group: string}>
     */
    public function choices(): array
    {
        $choices = [];

        foreach (config('eolas.navigation', []) as $section) {
            if (! is_array($section)) {
                continue;
            }

            foreach ($section['items'] ?? [] as $item) {
                if (! is_array($item) || ! isset($item['route'], $item['label'])) {
                    continue;
                }

                $choices[] = [
                    'label' => (string) $item['label'],
                    'route' => (string) $item['route'],
                    'group' => (string) ($section['label'] ?? ''),
                ];
            }
        }

        return $choices;
    }
}
