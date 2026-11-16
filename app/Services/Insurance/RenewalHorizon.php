<?php

namespace App\Services\Insurance;

use App\Enums\PolicyStatus;
use App\Enums\RenewalStatus;
use App\Models\InsurancePolicy;
use App\Models\Renewal;

class RenewalHorizon
{
    public function openUpcoming(?int $days = null): int
    {
        $days ??= (int) config('eolas.renewal_horizon_days');
        $created = 0;

        InsurancePolicy::withoutGlobalScopes()
            ->where('status', PolicyStatus::Live)
            ->whereDate('renewal_date', '<=', now()->addDays($days)->toDateString())
            ->whereDate('renewal_date', '>=', now()->toDateString())
            ->orderBy('id')
            ->each(function (InsurancePolicy $policy) use (&$created): void {
                $open = Renewal::withoutGlobalScopes()
                    ->where('policy_id', $policy->id)
                    ->whereIn('status', [
                        RenewalStatus::Upcoming->value,
                        RenewalStatus::Invited->value,
                        RenewalStatus::Quoted->value,
                    ])
                    ->exists();

                if ($open) {
                    return;
                }

                Renewal::query()->create([
                    'policy_id' => $policy->id,
                    'brand_id' => $policy->brand_id,
                    'status' => RenewalStatus::Upcoming,
                    'renewal_date' => $policy->renewal_date,
                ]);

                $created++;
            });

        return $created;
    }
}
