<?php

namespace App\Services\Quotes;

use App\Enums\PolicyStatus;
use App\Models\InsurancePolicy;
use App\Models\Insurer;
use App\Models\Quotation;
use App\Models\SimulatedPayment;
use App\Services\ActivityRecorder;
use Illuminate\Support\Carbon;

/**
 * Records one demonstration policy for a verified simulated payment.
 *
 * The policy is an Eòlas record. It is not an insurer-issued policy and
 * Open GI has not bound cover.
 */
class SimulatedPolicyIssuer
{
    public function __construct(private ActivityRecorder $activity) {}

    public function record(SimulatedPayment $payment): ?InsurancePolicy
    {
        if (! $this->allowed() || $payment->status !== 'succeeded' || $payment->simulated !== true) {
            return null;
        }

        $existing = InsurancePolicy::query()->where('simulated_payment_id', $payment->id)->first();

        if ($existing instanceof InsurancePolicy) {
            return $existing;
        }

        $payment->loadMissing('quotation.customer', 'quotation.latestVersion', 'selection');
        $quotation = $payment->quotation;

        if (! $quotation instanceof Quotation || ! filled($quotation->legal_entity_id) || ! filled($quotation->product_id)) {
            return null;
        }

        $snapshot = is_array($payment->snapshot) ? $payment->snapshot : [];
        $selection = is_array($payment->selection?->snapshot) ? $payment->selection->snapshot : [];
        $insurerName = filled($payment->selection?->insurer_name) ? (string) $payment->selection->insurer_name : null;
        $insurer = filled($insurerName) ? Insurer::query()->where('name', $insurerName)->first() : null;
        $inception = $quotation->inception_date instanceof Carbon
            ? $quotation->inception_date->copy()
            : ($payment->created_at instanceof Carbon ? $payment->created_at->copy()->startOfDay() : now()->startOfDay());
        $expiry = $quotation->expiry_date instanceof Carbon
            ? $quotation->expiry_date->copy()
            : $inception->copy()->addYear()->subDay();
        $total = $this->money($payment->amount) ?? '0.00';
        $gross = $this->money($selection['pre_ipt_premium'] ?? null);
        $ipt = null;

        if ($gross !== null && bccomp($gross, $total, 2) <= 0) {
            $ipt = bcsub($total, $gross, 2);
        } else {
            $gross = $total;
        }

        $recorded = [
            'simulation' => true,
            'open_gi_bound' => false,
            'insurer_issued' => false,
            'customer_id' => $quotation->customer_id,
            'brand_id' => $quotation->brand_id,
            'product_id' => $quotation->product_id,
            'insurer_name' => $insurerName,
            'scheme' => $selection['scheme'] ?? null,
            'quotation_reference' => $quotation->reference,
            'quote_version_id' => $payment->quote_version_id,
            'quote_version_number' => $snapshot['version_number'] ?? $quotation->latestVersion?->version_number,
            'quotation_snapshot' => $quotation->latestVersion?->proposal_data,
            'open_gi_reference' => $snapshot['open_gi_reference'] ?? null,
            'simulated_broker_reference' => $quotation->simulated_broker_reference,
            'purchased_broker_reference' => $quotation->purchased_broker_reference,
            'policy_reference' => 'SIM-'.$quotation->reference,
            'inception_date' => $inception->toDateString(),
            'expiry_date' => $expiry->toDateString(),
            'premium' => $gross,
            'ipt' => $ipt,
            'ipt_recorded' => $ipt !== null,
            'fees' => null,
            'fees_recorded' => false,
            'total_payable' => $total,
            'payment_reference' => $payment->transaction_reference,
            'payment_status' => $payment->status,
            'agent_id' => $payment->user_id,
            'purchased_at' => $payment->created_at?->toIso8601String(),
        ];

        $policy = InsurancePolicy::query()->create([
            'brand_id' => $quotation->brand_id,
            'legal_entity_id' => $quotation->legal_entity_id,
            'customer_id' => $quotation->customer_id,
            'quotation_id' => $quotation->id,
            'product_id' => $quotation->product_id,
            'insurer_id' => $insurer?->id,
            'scheme_id' => null,
            'policy_number' => 'SIM-'.$quotation->reference,
            'status' => PolicyStatus::Simulated,
            'simulated' => true,
            'simulated_payment_id' => $payment->id,
            'inception_date' => $inception->toDateString(),
            'expiry_date' => $expiry->toDateString(),
            'renewal_date' => $expiry->toDateString(),
            'currency' => filled($payment->currency) ? $payment->currency : 'GBP',
            'created_by' => $payment->user_id,
            'updated_by' => $payment->user_id,
        ]);
        $version = $policy->versions()->create([
            'version_number' => 1,
            'transaction_type' => 'demonstration_payment',
            'status' => PolicyStatus::Simulated->value,
            'effective_from' => $inception->toDateString(),
            'effective_to' => $expiry->toDateString(),
            'snapshot' => $recorded,
            'gross_premium' => $gross,
            'ipt' => $ipt ?? '0.00',
            'fees' => '0.00',
            'total' => $total,
            'created_by' => $payment->user_id,
        ]);
        $policy->transactions()->create([
            'policy_version_id' => $version->id,
            'type' => 'demonstration_payment',
            'effective_date' => $inception->toDateString(),
            'gross_premium' => $gross,
            'ipt' => $ipt ?? '0.00',
            'commission' => '0.00',
            'fees' => '0.00',
            'net_amount' => $total,
            'description' => 'Demonstration payment '.$payment->transaction_reference.'. Open GI has not bound cover.',
            'created_by' => $payment->user_id,
        ]);
        $this->activity->record(
            $policy,
            'policy.simulated_recorded',
            'Demonstration policy '.$policy->policy_number.' recorded. Open GI has not bound cover.',
            $quotation->customer_id,
            ['simulated' => true, 'policy_issued' => false, 'payment_id' => $payment->id],
        );

        return $policy;
    }

    public function reconcile(): int
    {
        if (! $this->allowed()) {
            return 0;
        }

        $created = 0;
        SimulatedPayment::query()
            ->where('status', 'succeeded')
            ->where('simulated', true)
            ->whereDoesntHave('policy')
            ->orderBy('id')
            ->each(function (SimulatedPayment $payment) use (&$created): void {
                $policy = $this->record($payment);

                if ($policy instanceof InsurancePolicy) {
                    $created++;
                }
            });

        return $created;
    }

    public function allowed(): bool
    {
        if (app()->environment('production')) {
            return config('eolas.demonstration_environment') === true
                && config('eolas.payment_simulator') === true;
        }

        return config('eolas.payment_simulator') !== false;
    }

    private function money(mixed $value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }

        return bcadd((string) $value, '0', 2);
    }
}
