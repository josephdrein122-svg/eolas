<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'brand_id', 'provider_scheme_id', 'active', 'new_business', 'renewals',
    'agent_available', 'customer_available', 'referral_only', 'adjustment_direction',
    'adjustment_basis', 'adjustment_value', 'adjustment_status', 'funding_source',
    'permitted_limit', 'notes', 'effective_from', 'effective_until', 'updated_by',
    'approved_by', 'approved_at',
])]
class BrokerSchemeControl extends Model
{
    use BelongsToBrand, HasUlids;

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'new_business' => 'boolean',
            'renewals' => 'boolean',
            'agent_available' => 'boolean',
            'customer_available' => 'boolean',
            'referral_only' => 'boolean',
            'adjustment_value' => 'decimal:2',
            'permitted_limit' => 'decimal:2',
            'effective_from' => 'date',
            'effective_until' => 'date',
            'approved_at' => 'datetime',
        ];
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(ProviderScheme::class, 'provider_scheme_id');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function displayStatus(): string
    {
        if ($this->adjustment_direction === 'none' || (string) $this->adjustment_value === '0.00') {
            return 'No adjustment';
        }

        $today = now()->toDateString();

        if ($this->effective_until !== null && $this->effective_until->toDateString() < $today) {
            return 'Expired';
        }

        if ($this->effective_from !== null && $this->effective_from->toDateString() > $today) {
            return 'Scheduled';
        }

        if ($this->adjustment_status === 'paused' || ! $this->active) {
            return 'Paused';
        }

        if ($this->adjustment_status !== 'active' || $this->funding_source === null || $this->permitted_limit === null || $this->referral_only || $this->scheme?->discovery_status === 'inactive') {
            return 'Requires approval / configuration';
        }

        return 'Active';
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'active' => $this->active,
            'new_business' => $this->new_business,
            'renewals' => $this->renewals,
            'agent_available' => $this->agent_available,
            'customer_available' => $this->customer_available,
            'referral_only' => $this->referral_only,
            'adjustment_direction' => $this->adjustment_direction,
            'adjustment_basis' => $this->adjustment_basis,
            'adjustment_value' => (string) $this->adjustment_value,
            'adjustment_status' => $this->adjustment_status,
            'funding_source' => $this->funding_source,
            'permitted_limit' => $this->permitted_limit !== null ? (string) $this->permitted_limit : null,
            'notes' => $this->notes,
            'effective_from' => $this->effective_from?->toDateString(),
            'effective_until' => $this->effective_until?->toDateString(),
            'discovery_status' => $this->scheme?->discovery_status,
        ];
    }
}
