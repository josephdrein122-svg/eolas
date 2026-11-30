<?php

namespace App\Services\Quotes;

use App\Enums\PaymentStatus;
use App\Enums\PurchaseStatus;
use App\Enums\QuoteWorkflowState;
use App\Models\InsurerQuoteSelection;
use App\Models\Quotation;
use App\Models\SimulatedPayment;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Sales\CustomerOfferGate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Local demonstration checkout. It never contacts a payment provider or stores a card number.
 */
class SimulatedCheckout
{
    public function __construct(
        private BrokerReferenceAllocator $references,
        private ActivityRecorder $activity,
        private SimulatedPolicyIssuer $policies,
        private CustomerOfferGate $offers,
    ) {}

    public function allowed(): bool
    {
        if (app()->environment('production')) {
            return config('eolas.demonstration_environment') === true
                && config('eolas.payment_simulator') === true;
        }

        return config('eolas.payment_simulator') !== false;
    }

    public function complete(Quotation $quotation, InsurerQuoteSelection $selection, User $agent, string $outcome, string $idempotencyKey): SimulatedPayment
    {
        abort_unless($this->allowed(), 403);
        $this->offers->assertSettled($quotation);

        if ($selection->quotation_id !== $quotation->id || $selection->superseded_at !== null) {
            throw ValidationException::withMessages([
                'outcome' => 'Select a current insurer quotation before the demonstration payment.',
            ]);
        }

        $status = match ($outcome) {
            'success' => 'succeeded',
            'declined' => 'declined',
            'cancelled' => 'cancelled',
            default => null,
        };

        if ($status === null) {
            throw ValidationException::withMessages([
                'outcome' => 'Choose a demonstration payment outcome.',
            ]);
        }

        if (! is_numeric($selection->annual_premium) || (float) $selection->annual_premium <= 0) {
            throw ValidationException::withMessages([
                'outcome' => 'The selected quotation has no payable premium.',
            ]);
        }

        try {
            return DB::transaction(function () use ($quotation, $selection, $agent, $status, $idempotencyKey): SimulatedPayment {
                Quotation::query()->whereKey($quotation->id)->lockForUpdate()->first();
                $succeeded = SimulatedPayment::query()
                    ->where('quotation_id', $quotation->id)
                    ->where('status', 'succeeded')
                    ->first();

                if ($succeeded instanceof SimulatedPayment) {
                    $this->policies->record($succeeded);

                    return $succeeded;
                }

                $existing = SimulatedPayment::query()->where('idempotency_key', $idempotencyKey)->first();

                if ($existing instanceof SimulatedPayment) {
                    if ($existing->quotation_id !== $quotation->id) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => 'This demonstration payment has already been used.',
                        ]);
                    }

                    if ($existing->status === 'succeeded') {
                        $this->policies->record($existing);
                    }

                    return $existing;
                }

                $quotation->loadMissing('latestVersion');
                $snapshot = is_array($selection->snapshot) ? $selection->snapshot : [];
                $payment = SimulatedPayment::query()->create([
                    'brand_id' => $quotation->brand_id,
                    'quotation_id' => $quotation->id,
                    'quote_version_id' => $quotation->latestVersion?->id,
                    'insurer_quote_selection_id' => $selection->id,
                    'customer_id' => $quotation->customer_id,
                    'user_id' => $agent->id,
                    'amount' => $selection->annual_premium,
                    'currency' => filled($quotation->currency) ? $quotation->currency : 'GBP',
                    'status' => $status,
                    'transaction_reference' => 'DEMO-'.Str::upper((string) Str::ulid()),
                    'idempotency_key' => $idempotencyKey,
                    'simulated' => true,
                    'snapshot' => [
                        'simulation' => true,
                        'provider_contacted' => false,
                        'insurer_name' => $selection->insurer_name,
                        'eolas_reference' => $quotation->reference,
                        'open_gi_reference' => $snapshot['quote_reference'] ?? null,
                        'version_number' => $quotation->latestVersion?->version_number,
                        'selection_id' => $selection->id,
                        'outcome' => $status,
                    ],
                ]);

                if ($status !== 'succeeded') {
                    if ($status === 'declined') {
                        $quotation->update(['payment_status' => PaymentStatus::Failed]);
                    }

                    $this->activity->record(
                        $quotation,
                        'payment.simulated_'.$status,
                        $status === 'declined'
                            ? 'Simulated payment declined for '.$selection->insurer_name.'. No purchase or broker reference was recorded.'
                            : 'Simulated payment cancelled for '.$selection->insurer_name.'. No purchase or broker reference was recorded.',
                        $quotation->customer_id,
                        [
                            'simulated' => true,
                            'status' => $status,
                            'transaction_reference' => $payment->transaction_reference,
                            'provider_contacted' => false,
                        ],
                    );

                    return $payment;
                }

                $reference = $this->references->allocate($quotation, 'purchase');
                $quotation->update([
                    'workflow_state' => QuoteWorkflowState::PurchaseSimulated,
                    'payment_status' => PaymentStatus::Confirmed,
                    'purchase_status' => PurchaseStatus::CheckoutCompleted,
                ]);
                $quotation->refresh();
                $policy = $this->policies->record($payment->fresh());
                $this->activity->record(
                    $quotation,
                    'payment.simulated_succeeded',
                    'Payment successful — simulated. Broker reference '.$reference.'. Demonstration policy '.($policy?->policy_number ?? 'not recorded').'. No money was taken and Open GI has not bound cover.',
                    $quotation->customer_id,
                    [
                        'simulated' => true,
                        'status' => 'succeeded',
                        'transaction_reference' => $payment->transaction_reference,
                        'purchased_broker_reference' => $reference,
                        'simulated_broker_reference' => $quotation->simulated_broker_reference,
                        'provider_contacted' => false,
                        'policy_issued' => false,
                        'demonstration_policy' => $policy?->policy_number,
                    ],
                );

                return $payment;
            });
        } catch (QueryException $exception) {
            $existing = SimulatedPayment::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing instanceof SimulatedPayment && $existing->quotation_id === $quotation->id) {
                if ($existing->status === 'succeeded') {
                    $this->policies->record($existing);
                }

                return $existing;
            }

            throw $exception;
        }
    }
}
