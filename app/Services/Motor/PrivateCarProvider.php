<?php

namespace App\Services\Motor;

use App\Models\Brand;
use Illuminate\Support\Facades\Context;

/**
 * Resolves Private Car rating from the quotation brand. Taxi is not selected here.
 * An unknown brand stays unconfigured and cannot borrow another brand's provider.
 */
class PrivateCarProvider
{
    public function rating(?Brand $brand = null): string
    {
        return $this->resolved($brand)['rating'];
    }

    public function vehicle(?Brand $brand = null): string
    {
        return $this->resolved($brand)['vehicle'];
    }

    public function questions(?Brand $brand = null): string
    {
        return $this->resolved($brand)['questions'];
    }

    public function ratingEnabled(?Brand $brand = null): bool
    {
        $resolved = $this->resolved($brand);

        return $resolved['rating_enabled'] && $resolved['rating'] !== 'unconfigured';
    }

    public function usesNvtRating(?Brand $brand = null): bool
    {
        return $this->rating($brand) === 'nvt' && $this->ratingEnabled($brand);
    }

    public function usesNvtVehicle(?Brand $brand = null): bool
    {
        return $this->vehicle($brand) === 'nvt';
    }

    /**
     * @return array<string, mixed>
     */
    public function unavailable(string $state): array
    {
        $pending = $state === 'pending';

        return [
            'provider' => $pending ? 'nvt' : 'unconfigured',
            'ready' => false,
            'open' => false,
            'can_rate' => false,
            'without_abi' => false,
            'attempts' => 0,
            'select_list' => '',
            'rating_state' => $pending ? 'pending' : 'unconfigured',
            'blockers' => [$pending
                ? 'NVT Private Car rating is not available for this branch.'
                : 'Private Car rating is not configured for this branch.'],
            'missing' => [],
            'uncertainties' => [],
            'product_code' => '',
            'vehicle_type' => '',
            'source' => '',
            'intermediary' => '',
            'unplaced' => [],
        ];
    }

    /**
     * @return array{rating: string, vehicle: string, questions: string, rating_enabled: bool}
     */
    private function resolved(?Brand $brand): array
    {
        $brand = $this->brand($brand);
        $code = strtoupper(trim((string) ($brand?->code ?? '')));
        $configured = config('integrations.private_car.brands.'.$code);

        if (is_array($configured)) {
            return $this->normalise($configured);
        }

        if ($code === '' || $code === 'HBR') {
            return $this->normalise([
                'rating_provider' => config('integrations.private_car.all_sport.rating_provider', 'open_gi'),
                'vehicle_provider' => config('integrations.private_car.all_sport.vehicle_provider', 'open_gi'),
                'question_provider' => 'open_gi',
                'rating_enabled' => true,
            ]);
        }

        return ['rating' => 'unconfigured', 'vehicle' => 'unconfigured', 'questions' => 'unconfigured', 'rating_enabled' => false];
    }

    private function brand(?Brand $brand): ?Brand
    {
        if ($brand instanceof Brand) {
            return $brand;
        }

        $brandId = Context::get('brand_id');

        return is_string($brandId) ? Brand::query()->find($brandId) : null;
    }

    /**
     * @param  array<string, mixed>  $configured
     * @return array{rating: string, vehicle: string, questions: string, rating_enabled: bool}
     */
    private function normalise(array $configured): array
    {
        $vehicle = $this->choice($configured['vehicle_provider'] ?? null);

        return [
            'rating' => $this->choice($configured['rating_provider'] ?? null),
            'vehicle' => $vehicle,
            'questions' => $this->choice($configured['question_provider'] ?? $vehicle),
            'rating_enabled' => ($configured['rating_enabled'] ?? false) === true,
        ];
    }

    private function choice(mixed $value): string
    {
        $provider = strtolower(trim((string) $value));

        return in_array($provider, ['nvt', 'open_gi'], true) ? $provider : 'unconfigured';
    }
}
