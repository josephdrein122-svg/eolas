<?php

namespace App\Services\Insurance;

use App\Enums\PolicyStatus;
use App\Enums\QuoteStatus;
use App\Enums\RenewalStatus;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Insurer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Scheme;
use App\Services\ActivityRecorder;
use App\Services\ReferenceGenerator;
use App\Services\Sales\CustomerOfferGate;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InsurancePolicyService
{
    public function __construct(
        private ReferenceGenerator $references,
        private ActivityRecorder $activity,
        private AllSportNewBusinessDocuments $saleDocuments,
        private CustomerOfferGate $offers,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?Quotation $quotation = null): InsurancePolicy
    {
        if ($quotation instanceof Quotation) {
            $this->offers->assertSettled($quotation);
        }

        $customer = $quotation?->customer ?? Customer::query()->find($data['customer_id'] ?? null);
        if (! $customer instanceof Customer) {
            throw ValidationException::withMessages([
                'customer_id' => 'Choose a customer for this brand.',
            ]);
        }

        $brand = $customer->brand;
        $productId = $quotation?->product_id ?? $data['product_id'];
        $insurerId = $data['insurer_id'] ?? null;
        $productAvailable = Product::query()
            ->whereKey($productId)
            ->whereHas('brands', fn ($query) => $query->where('brands.id', $brand->id))
            ->exists();

        if (! $productAvailable) {
            throw ValidationException::withMessages([
                'product_id' => 'Choose a product for this brand.',
            ]);
        }

        if (! $insurerId || ! Insurer::query()->whereKey($insurerId)->exists()) {
            throw ValidationException::withMessages([
                'insurer_id' => 'Choose a demonstration insurer. No live insurer is contacted.',
            ]);
        }

        if (filled($data['scheme_id'] ?? null) && ! Scheme::query()->whereKey($data['scheme_id'])->where('insurer_id', $insurerId)->exists()) {
            throw ValidationException::withMessages([
                'scheme_id' => 'Choose a scheme for the selected insurer.',
            ]);
        }

        $requestedStatus = $data['status'] ?? PolicyStatus::Pending->value;
        $status = $requestedStatus instanceof PolicyStatus
            ? $requestedStatus
            : PolicyStatus::tryFrom((string) $requestedStatus);
        if (! $status instanceof PolicyStatus) {
            throw ValidationException::withMessages([
                'status' => 'Choose a policy status.',
            ]);
        }

        $gross = Money::of($data['gross_premium'] ?? $quotation?->latestVersion?->gross_premium) ?? '0.00';
        $ipt = Money::of($data['ipt'] ?? $quotation?->latestVersion?->ipt) ?? '0.00';
        $fees = Money::of($data['fees'] ?? $quotation?->latestVersion?->fees) ?? '0.00';
        $total = Money::sum($gross, $ipt, $fees);
        $inception = filled($data['inception_date'] ?? null)
            ? (string) $data['inception_date']
            : $quotation?->inception_date?->toDateString();
        if (! is_string($inception) || $inception === '') {
            throw ValidationException::withMessages([
                'inception_date' => 'Please enter the policy inception date.',
            ]);
        }

        $expiry = filled($data['expiry_date'] ?? null)
            ? (string) $data['expiry_date']
            : $quotation?->expiry_date?->toDateString();
        if (! is_string($expiry) || $expiry === '') {
            $expiry = Carbon::parse($inception)->addYear()->subDay()->toDateString();
        }

        $inceptionDate = Carbon::parse($inception)->startOfDay();
        $expiryDate = Carbon::parse($expiry)->startOfDay();
        if ($expiryDate->lessThanOrEqualTo($inceptionDate)) {
            throw ValidationException::withMessages([
                'expiry_date' => 'The expiry date must be after the inception date.',
            ]);
        }

        return DB::transaction(function () use ($customer, $brand, $quotation, $productId, $insurerId, $data, $gross, $ipt, $fees, $total, $inception, $expiry, $status): InsurancePolicy {
            $policy = InsurancePolicy::query()->create([
                'brand_id' => $brand->id,
                'legal_entity_id' => $brand->legal_entity_id,
                'customer_id' => $customer->id,
                'quotation_id' => $quotation?->id,
                'product_id' => $productId,
                'insurer_id' => $insurerId,
                'scheme_id' => $data['scheme_id'] ?? null,
                'policy_number' => $this->references->next($brand, 'policy', 'POL'),
                'status' => $status,
                'inception_date' => $inception,
                'expiry_date' => $expiry,
                'renewal_date' => $expiry,
                'currency' => 'GBP',
            ]);

            $version = $policy->versions()->create([
                'version_number' => 1,
                'transaction_type' => 'new_business',
                'status' => 'active',
                'effective_from' => $inception,
                'effective_to' => $expiry,
                'snapshot' => [
                    'demonstration' => true,
                    'insurer_issued' => false,
                    'record_type' => $status === PolicyStatus::Live ? 'existing_in_force_record' : 'manual_record',
                    'customer' => $customer->display_name,
                    'product_id' => $productId,
                    'note' => filled($data['risk_summary'] ?? null)
                        ? (string) $data['risk_summary']
                        : 'Demonstration policy. No insurer transaction was sent.',
                ],
                'gross_premium' => $gross,
                'ipt' => $ipt,
                'fees' => $fees,
                'total' => $total,
                'created_by' => auth()->id(),
            ]);

            $policy->transactions()->create([
                'policy_version_id' => $version->id,
                'type' => 'new_business',
                'effective_date' => $inception,
                'gross_premium' => $gross,
                'ipt' => $ipt,
                'commission' => '0.00',
                'fees' => $fees,
                'net_amount' => $total,
                'description' => 'Demonstration new business transaction. No payment was taken.',
                'created_by' => auth()->id(),
            ]);

            if ($status === PolicyStatus::Live) {
                $policy->renewals()->create([
                    'brand_id' => $brand->id,
                    'status' => RenewalStatus::Upcoming,
                    'renewal_date' => $expiry,
                ]);
            }

            if ($quotation && $status === PolicyStatus::Live) {
                $quotation->status = QuoteStatus::Converted;
                $quotation->save();
                $this->activity->record($quotation, 'quote.converted', 'The quotation was marked converted when an existing in-force policy record was created. This is not an insurer confirmation.', $customer->id, [
                    'demonstration' => true,
                    'insurer_called' => false,
                ]);
            }

            $this->activity->record($policy, 'policy.created', $status === PolicyStatus::Live
                ? 'Existing in-force policy '.$policy->policy_number.' recorded. No insurer was contacted.'
                : 'Policy record '.$policy->policy_number.' created for the customer file. No insurer was contacted.', $customer->id, [
                    'demonstration' => true,
                    'insurer_issued' => false,
                    'status' => $status->value,
                ]);

            $this->saleDocuments->request($policy);

            return $policy;
        });
    }
}
