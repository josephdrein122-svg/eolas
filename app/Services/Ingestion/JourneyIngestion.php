<?php

namespace App\Services\Ingestion;

use App\Enums\IngestionEventType;
use App\Enums\IngestionStatus;
use App\Enums\IntegrationProvider;
use App\Enums\PaymentStatus;
use App\Enums\PolicyStatus;
use App\Enums\PurchaseStatus;
use App\Enums\QuoteStatus;
use App\Enums\ReconciliationStatus;
use App\Enums\RecordStatus;
use App\Enums\RenewalStatus;
use App\Integrations\Brooms\BroomsPolicySubmission;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\ExternalReference;
use App\Models\IngestionEvent;
use App\Models\InsurancePolicy;
use App\Models\InsuredRisk;
use App\Models\IntegrationAuditEvent;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Scheme;
use App\Models\Vehicle;
use App\Services\ActivityRecorder;
use App\Services\Insurance\AllSportNewBusinessDocuments;
use App\Services\ReferenceGenerator;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

class JourneyIngestion
{
    public function __construct(
        private IngestionCustomerResolver $customers,
        private ReferenceGenerator $references,
        private ActivityRecorder $activity,
        private BroomsPolicySubmission $brooms,
        private GapProductIngestion $gap,
        private WeddingProductIngestion $wedding,
        private AllSportNewBusinessDocuments $saleDocuments,
    ) {}

    public function process(string $eventId): void
    {
        $event = IngestionEvent::withoutGlobalScopes()->find($eventId);

        if (! $event instanceof IngestionEvent) {
            return;
        }

        if ($event->status === IngestionStatus::Processed && ! in_array($event->brooms_status, ['timeout', 'failed'], true)) {
            return;
        }

        $brand = $this->brand($event->provider);

        if (! $brand instanceof Brand) {
            $this->fail($event, ReconciliationStatus::UnmatchedReference, 'The source brand is not configured.');

            return;
        }

        if (Context::has('brand_id')) {
            Context::forget('brand_id');
        }

        Context::add('brand_id', $brand->id);

        try {
            $event->brand_id = $brand->id;
            $event->attempt_count++;
            $event->save();

            if ($event->status === IngestionStatus::Processed) {
                $this->retryBrooms($event);

                return;
            }

            match ($event->event_type) {
                IngestionEventType::Customer => $this->importCustomer($event, $brand),
                IngestionEventType::Quotation => $this->importQuotation($event, $brand),
                IngestionEventType::Payment => $this->importPayment($event, $brand),
                IngestionEventType::Policy => $this->importPolicy($event, $brand),
            };
        } finally {
            if (Context::has('brand_id')) {
                Context::forget('brand_id');
            }
        }
    }

    private function importCustomer(IngestionEvent $event, Brand $brand): void
    {
        $incoming = InboundValues::array($event->payload, 'customer');

        if (InboundValues::text($incoming['last_name'] ?? null) === null && InboundValues::text($incoming['first_name'] ?? null) === null) {
            $this->fail($event, ReconciliationStatus::UnmatchedCustomer, 'The customer name was not supplied.');

            return;
        }

        $resolved = $this->customers->resolve($brand, $incoming);
        $event->customer_id = $resolved['customer']->id;
        $this->complete($event, $resolved['review'] ? ReconciliationStatus::Review : ReconciliationStatus::Matched);
    }

    private function importQuotation(IngestionEvent $event, Brand $brand): void
    {
        $incoming = InboundValues::array($event->payload, 'customer');
        $quoteReference = InboundValues::text($event->payload['quote_reference'] ?? null, 100);

        if ($quoteReference === null) {
            $this->fail($event, ReconciliationStatus::UnmatchedReference, 'The quotation reference was not supplied.');

            return;
        }

        if (InboundValues::text($incoming['last_name'] ?? null) === null) {
            $this->fail($event, ReconciliationStatus::UnmatchedCustomer, 'The customer name was not supplied.');

            return;
        }

        $inception = InboundValues::date($event->payload['inception_date'] ?? null);

        if ($inception === null) {
            $this->fail($event, ReconciliationStatus::UnmatchedReference, 'The inception date was not supplied.');

            return;
        }

        $product = $this->catalogueProduct($event->provider, $brand);

        if (! $product instanceof Product) {
            $this->fail($event, ReconciliationStatus::UnmatchedReference, 'The product is not available for this brand.');

            return;
        }

        $resolved = $this->customers->resolve($brand, $incoming);
        $profile = $this->productFor($event->provider);
        $proposal = $profile->proposal($event->payload);
        $quotation = $this->storeQuotation($event, $brand, $product, $resolved['customer']->id, $quoteReference, $proposal, $inception);
        $this->storeVehicle($brand, $resolved['customer']->id, $profile->vehicleAttributes($event->payload), $proposal);
        $event->customer_id = $resolved['customer']->id;
        $event->quotation_id = $quotation->id;
        $event->brooms_status = 'not_required';
        $this->complete($event, $resolved['review'] ? ReconciliationStatus::Review : ReconciliationStatus::Matched);
    }

    private function importPayment(IngestionEvent $event, Brand $brand): void
    {
        $quotation = $this->requireQuotation($event, $brand);

        if (! $quotation instanceof Quotation) {
            return;
        }

        $this->applyCommercialStatus($quotation, $event->payload);
        $this->activity->record($quotation, 'payment.updated', 'Payment status imported. This does not create insurance cover.', $quotation->customer_id, [
            'payment_status' => $quotation->payment_status?->value,
            'purchase_status' => $quotation->purchase_status?->value,
        ]);
        $event->customer_id = $quotation->customer_id;
        $event->quotation_id = $quotation->id;
        $event->brooms_status = 'not_required';
        $this->complete($event, ReconciliationStatus::Matched);
    }

    private function importPolicy(IngestionEvent $event, Brand $brand): void
    {
        $quotation = $this->requireQuotation($event, $brand);

        if (! $quotation instanceof Quotation) {
            return;
        }

        if ($quotation->payment_status !== PaymentStatus::Confirmed) {
            $this->fail($event, ReconciliationStatus::Matched, 'Payment has not been confirmed, so no policy was created.');
            $event->customer_id = $quotation->customer_id;
            $event->quotation_id = $quotation->id;
            $event->save();

            return;
        }

        $externalPolicy = InboundValues::text($event->payload['external_policy_reference'] ?? null, 100);

        if ($externalPolicy === null) {
            $this->fail($event, ReconciliationStatus::UnmatchedReference, 'The external policy reference was not supplied.');

            return;
        }

        $existing = $this->policyFor($event->provider, $externalPolicy);

        if ($existing instanceof InsurancePolicy) {
            $event->policy_id = $existing->id;
            $event->customer_id = $existing->customer_id;
            $event->quotation_id = $existing->quotation_id;
            $this->finishPolicy($event, $existing);

            return;
        }

        $scheme = $this->scheme($quotation->product, $event->payload) ?? $quotation->latestVersion?->options()->with('scheme')->first()?->scheme;

        if (! $scheme instanceof Scheme) {
            $this->fail($event, ReconciliationStatus::UnmatchedReference, 'The insurer scheme was not recognised, so no policy was created.');

            return;
        }

        $policy = $this->createPolicy($quotation, $scheme, $externalPolicy, $event->provider);
        $event->policy_id = $policy->id;
        $event->customer_id = $policy->customer_id;
        $event->quotation_id = $quotation->id;
        $this->finishPolicy($event, $policy);
    }

    private function finishPolicy(IngestionEvent $event, InsurancePolicy $policy): void
    {
        $this->recordSuppliedReferences($event, $policy);
        $profile = $this->productFor($event->provider);
        $event->brooms_status = $profile->submitsToBrooms() ? $event->brooms_status : 'not_required';
        $this->complete($event, ReconciliationStatus::Complete);

        if ($profile->submitsToBrooms()) {
            $this->brooms->submit($policy, $event->fresh() ?? $event);
        }
    }

    private function retryBrooms(IngestionEvent $event): void
    {
        $policy = InsurancePolicy::withoutGlobalScopes()->find($event->policy_id);

        if ($policy instanceof InsurancePolicy && $this->productFor($event->provider)->submitsToBrooms()) {
            $this->brooms->submit($policy, $event);
        }
    }

    /**
     * @param  array<string, mixed>  $proposal
     */
    private function storeQuotation(IngestionEvent $event, Brand $brand, Product $product, string $customerId, string $quoteReference, array $proposal, string $inception): Quotation
    {
        $quotation = $this->quotationFor($event->provider, $brand, $quoteReference);
        $expiry = $this->expiry($event->payload, $proposal, $inception);
        $amounts = $this->amounts($event->payload);

        if (! $quotation instanceof Quotation) {
            $quotation = Quotation::query()->create([
                'brand_id' => $brand->id,
                'legal_entity_id' => $brand->legal_entity_id,
                'customer_id' => $customerId,
                'product_id' => $product->id,
                'product_version_id' => $product->versions()->where('status', 'active')->orderByDesc('version')->value('id'),
                'reference' => $this->references->next($brand, 'quote', 'QTE'),
                'status' => QuoteStatus::Quoted,
                'source' => $event->provider->value.'_website',
                'inception_date' => $inception,
                'expiry_date' => $expiry,
                'currency' => 'GBP',
            ]);

            ExternalReference::withoutGlobalScopes()->create([
                'brand_id' => $brand->id,
                'referenceable_type' => $quotation::class,
                'referenceable_id' => $quotation->id,
                'system' => $event->provider->value,
                'external_type' => 'quote',
                'external_id' => $quoteReference,
            ]);

            $this->activity->record($quotation, 'quote.imported', 'Quotation imported from a quotation website.', $customerId, [
                'reference' => $quotation->reference,
                'external_reference' => $quoteReference,
            ]);
        }

        $quotation->fill([
            'inception_date' => $inception,
            'expiry_date' => $expiry,
            'sales_channel' => InboundValues::text($event->payload['sales_channel'] ?? null, 50) ?? 'website',
            'source_website' => InboundValues::text($event->payload['source_website'] ?? null),
        ]);
        $this->applyCommercialStatus($quotation, $event->payload);
        $this->rememberReference($brand, $quotation, 'aggregator', 'quote', InboundValues::text($event->payload['aggregator_reference'] ?? null, 100));
        $customer = Customer::withoutGlobalScopes()->find($customerId);

        if ($customer instanceof Customer) {
            $this->rememberReference($brand, $customer, 'brooms', 'customer', InboundValues::text($event->payload['brooms_customer_reference'] ?? null, 100));
        }

        $latest = $quotation->versions()->orderByDesc('version_number')->first();
        $changed = json_encode($latest?->proposal_data) !== json_encode($proposal);

        if (! $latest || $changed) {
            $version = $quotation->versions()->create([
                'version_number' => ($latest->version_number ?? 0) + 1,
                'status' => QuoteStatus::Quoted,
                'proposal_data' => $proposal,
                'gross_premium' => $amounts['gross'],
                'net_premium' => $amounts['net'],
                'ipt' => $amounts['ipt'],
                'commission' => $amounts['commission'],
                'fees' => $amounts['fees'],
                'broker_fee' => $amounts['broker_fee'],
                'total' => $amounts['total'],
            ]);

            $scheme = $this->scheme($product, $event->payload);

            if ($scheme instanceof Scheme) {
                $version->options()->create([
                    'insurer_id' => $scheme->insurer_id,
                    'scheme_id' => $scheme->id,
                    'status' => QuoteStatus::Quoted,
                    'gross_premium' => $amounts['gross'],
                    'ipt' => $amounts['ipt'],
                    'fees' => $amounts['fees'],
                    'total' => $amounts['total'],
                    'currency' => 'GBP',
                    'response_data' => ['note' => 'Imported from the quotation website. No live insurer was contacted.'],
                    'external_reference' => $quoteReference,
                    'quoted_at' => now(),
                ]);
            }
        }

        return $quotation;
    }

    /**
     * @param  array<string, mixed>|null  $vehicle
     * @param  array<string, mixed>  $proposal
     */
    private function storeVehicle(Brand $brand, string $customerId, ?array $vehicle, array $proposal): void
    {
        if ($vehicle === null) {
            if (($proposal['product'] ?? null) !== 'wedding') {
                return;
            }

            $customer = Customer::query()->find($customerId);

            if ($customer) {
                $alreadyRecorded = $customer->insuredRisks()->where('type', 'wedding')->exists();

                if (! $alreadyRecorded) {
                    $customer->insuredRisks()->create([
                        'brand_id' => $brand->id,
                        'type' => 'wedding',
                        'label' => $proposal['risk_summary'] ?: 'Wedding',
                        'data' => $proposal,
                    ]);
                }
            }

            return;
        }

        $existing = Vehicle::query()
            ->where('customer_id', $customerId)
            ->where('registration', $vehicle['registration'])
            ->first();

        $record = $existing ?? Vehicle::query()->create([
            'brand_id' => $brand->id,
            'customer_id' => $customerId,
            ...$vehicle,
        ]);

        if ($existing) {
            $record->fill($vehicle)->save();
        }

        $alreadyRecorded = InsuredRisk::query()->where('vehicle_id', $record->id)->exists();

        if (! $alreadyRecorded) {
            $record->customer->insuredRisks()->create([
                'brand_id' => $brand->id,
                'type' => 'vehicle',
                'label' => trim($record->registration.' '.$record->make.' '.$record->model),
                'vehicle_id' => $record->id,
                'data' => $vehicle['data'] ?? [],
            ]);
        }
    }

    private function createPolicy(Quotation $quotation, Scheme $scheme, string $externalPolicy, IntegrationProvider $provider): InsurancePolicy
    {
        $version = $quotation->latestVersion;
        $inception = $quotation->inception_date->toDateString();
        $expiry = $quotation->expiry_date?->toDateString() ?? Carbon::parse($inception)->addYear()->subDay()->toDateString();
        $gross = $version?->gross_premium ?? '0.00';
        $ipt = $version?->ipt ?? '0.00';
        $fees = $version?->fees ?? '0.00';
        $total = $version?->total ?? Money::sum($gross, $ipt, $fees);
        $commission = $version?->commission ?? '0.00';

        return DB::transaction(function () use ($quotation, $scheme, $externalPolicy, $provider, $inception, $expiry, $gross, $ipt, $fees, $total, $commission, $version): InsurancePolicy {
            $policy = InsurancePolicy::query()->create([
                'brand_id' => $quotation->brand_id,
                'legal_entity_id' => $quotation->legal_entity_id,
                'customer_id' => $quotation->customer_id,
                'quotation_id' => $quotation->id,
                'product_id' => $quotation->product_id,
                'insurer_id' => $scheme->insurer_id,
                'scheme_id' => $scheme->id,
                'policy_number' => $this->references->next($quotation->brand, 'policy', 'POL'),
                'status' => PolicyStatus::Live,
                'inception_date' => $inception,
                'expiry_date' => $expiry,
                'renewal_date' => $expiry,
                'currency' => 'GBP',
            ]);

            $policy->versions()->create([
                'version_number' => 1,
                'transaction_type' => 'new_business',
                'status' => 'active',
                'effective_from' => $inception,
                'effective_to' => $expiry,
                'snapshot' => [
                    'imported' => true,
                    'source' => $quotation->source,
                    'external_policy_reference' => $externalPolicy,
                    'proposal' => $version?->proposal_data,
                    'payment_status' => $quotation->payment_status?->value,
                    'note' => 'Imported from the quotation website. Open GI has not been contacted.',
                ],
                'gross_premium' => $gross,
                'ipt' => $ipt,
                'fees' => $fees,
                'total' => $total,
            ]);

            $policy->transactions()->create([
                'type' => 'new_business',
                'effective_date' => $inception,
                'gross_premium' => $gross,
                'ipt' => $ipt,
                'commission' => $commission,
                'fees' => $fees,
                'net_amount' => $total,
                'description' => 'Imported new business. A confirmed payment is recorded separately and is not itself proof of cover.',
            ]);

            $policy->renewals()->create([
                'brand_id' => $quotation->brand_id,
                'status' => RenewalStatus::Upcoming,
                'renewal_date' => $expiry,
            ]);

            ExternalReference::withoutGlobalScopes()->create([
                'brand_id' => $quotation->brand_id,
                'referenceable_type' => $policy::class,
                'referenceable_id' => $policy->id,
                'system' => $provider->value,
                'external_type' => 'policy',
                'external_id' => $externalPolicy,
            ]);

            $quotation->status = QuoteStatus::Converted;
            $quotation->save();

            $this->activity->record($policy, 'policy.imported', 'Policy imported from a quotation website.', $policy->customer_id, [
                'policy_number' => $policy->policy_number,
                'external_policy_reference' => $externalPolicy,
            ]);

            $this->saleDocuments->request($policy);

            return $policy;
        });
    }

    private function requireQuotation(IngestionEvent $event, Brand $brand): ?Quotation
    {
        $quoteReference = InboundValues::text($event->payload['quote_reference'] ?? null, 100);

        if ($quoteReference === null) {
            $this->fail($event, ReconciliationStatus::UnmatchedReference, 'The quotation reference was not supplied.');

            return null;
        }

        $quotation = $this->quotationFor($event->provider, $brand, $quoteReference);

        if (! $quotation instanceof Quotation) {
            $this->fail($event, ReconciliationStatus::UnmatchedReference, 'No imported quotation matches this reference.');

            return null;
        }

        return $quotation;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyCommercialStatus(Quotation $quotation, array $payload): void
    {
        $purchase = InboundValues::text($payload['purchase_status'] ?? null, 40);
        $payment = InboundValues::text($payload['payment_status'] ?? null, 40);

        if ($purchase !== null && PurchaseStatus::tryFrom($purchase) instanceof PurchaseStatus) {
            $quotation->purchase_status = PurchaseStatus::from($purchase);
        }

        if ($payment !== null && PaymentStatus::tryFrom($payment) instanceof PaymentStatus) {
            $quotation->payment_status = PaymentStatus::from($payment);
        }

        $quotation->save();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $proposal
     */
    private function expiry(array $payload, array $proposal, string $inception): ?string
    {
        $expiry = InboundValues::date($payload['expiry_date'] ?? null);

        if ($expiry !== null) {
            return $expiry;
        }

        $term = $proposal['term_years'] ?? null;

        if (! is_int($term) || $term < 1) {
            return Carbon::parse($inception)->addYear()->subDay()->toDateString();
        }

        return Carbon::parse($inception)->addYears($term)->subDay()->toDateString();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{gross: ?string, net: ?string, ipt: ?string, fees: ?string, broker_fee: ?string, commission: ?string, total: string}
     */
    private function amounts(array $payload): array
    {
        $premium = InboundValues::array($payload, 'premium');
        $net = InboundValues::money($premium['net_premium'] ?? null);
        $ipt = InboundValues::money($premium['ipt'] ?? null);
        $fees = InboundValues::money($premium['fees'] ?? null);
        $gross = InboundValues::money($premium['gross_premium'] ?? null) ?? $net;

        return [
            'gross' => $gross,
            'net' => $net,
            'ipt' => $ipt,
            'fees' => $fees,
            'broker_fee' => InboundValues::money($premium['broker_fee'] ?? null),
            'commission' => InboundValues::money($premium['commission'] ?? null),
            'total' => InboundValues::money($premium['total'] ?? null) ?? Money::sum($gross, $ipt, $fees),
        ];
    }

    private function quotationFor(IntegrationProvider $provider, Brand $brand, string $reference): ?Quotation
    {
        $external = ExternalReference::withoutGlobalScopes()
            ->where('system', $provider->value)
            ->where('external_type', 'quote')
            ->where('external_id', $reference)
            ->first();

        if (! $external || $external->referenceable_type !== Quotation::class) {
            return null;
        }

        $quotation = Quotation::withoutGlobalScopes()->find($external->referenceable_id);

        return $quotation instanceof Quotation && $quotation->brand_id === $brand->id ? $quotation : null;
    }

    private function policyFor(IntegrationProvider $provider, string $reference): ?InsurancePolicy
    {
        $external = ExternalReference::withoutGlobalScopes()
            ->where('system', $provider->value)
            ->where('external_type', 'policy')
            ->where('external_id', $reference)
            ->first();

        if (! $external || $external->referenceable_type !== InsurancePolicy::class) {
            return null;
        }

        return InsurancePolicy::withoutGlobalScopes()->find($external->referenceable_id);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function scheme(Product $product, array $payload): ?Scheme
    {
        $schemeCode = InboundValues::text($payload['scheme_code'] ?? null, 50);

        if ($schemeCode !== null) {
            return Scheme::query()->where('product_id', $product->id)->where('code', $schemeCode)->first();
        }

        $insurerCode = InboundValues::text($payload['insurer_code'] ?? null, 50);

        if ($insurerCode === null) {
            return Scheme::query()->where('product_id', $product->id)->where('status', RecordStatus::Active)->first();
        }

        return Scheme::query()
            ->where('product_id', $product->id)
            ->whereHas('insurer', fn ($query) => $query->where('code', $insurerCode))
            ->first();
    }

    private function catalogueProduct(IntegrationProvider $provider, Brand $brand): ?Product
    {
        $code = $this->productFor($provider)->code();
        $product = Product::query()->where('code', $code)->first();

        if (! $product instanceof Product) {
            return null;
        }

        $available = $brand->products()
            ->where('products.id', $product->id)
            ->where('brand_product.is_active', true)
            ->exists();

        return $available ? $product : null;
    }

    private function productFor(IntegrationProvider $provider): ProductIngestion
    {
        return match ($provider) {
            IntegrationProvider::Gap => $this->gap,
            IntegrationProvider::Wedding => $this->wedding,
            default => throw new IngestionException('This source cannot be imported.'),
        };
    }

    private function brand(IntegrationProvider $provider): ?Brand
    {
        $code = (string) config('integrations.ingestion.sources.'.$provider->value.'.brand_code', '');

        if ($code === '') {
            return null;
        }

        return Brand::query()->where('code', $code)->first();
    }

    private function complete(IngestionEvent $event, ReconciliationStatus $reconciliation): void
    {
        $event->status = IngestionStatus::Processed;
        $event->reconciliation_status = $reconciliation;
        $event->processed_at = now();
        $event->error_message = null;
        $event->save();
        $this->audit($event, 'processed');
    }

    private function fail(IngestionEvent $event, ReconciliationStatus $reconciliation, string $message): void
    {
        $event->status = IngestionStatus::Failed;
        $event->reconciliation_status = $reconciliation;
        $event->error_message = $message;
        $event->save();
        $this->audit($event, 'failed');
    }

    private function audit(IngestionEvent $event, string $status): void
    {
        IntegrationAuditEvent::query()->create([
            'provider' => $event->provider,
            'operation' => 'ingest.'.$event->event_type->value,
            'status' => $status,
            'request_meta' => [
                'event_id' => $event->external_event_id,
                'live_call_made' => false,
            ],
            'response_meta' => [
                'reconciliation_status' => $event->reconciliation_status?->value,
            ],
            'error_message' => $event->error_message,
            'occurred_at' => now(),
        ]);
    }

    private function recordSuppliedReferences(IngestionEvent $event, InsurancePolicy $policy): void
    {
        $brand = Brand::query()->find($policy->brand_id);

        if (! $brand instanceof Brand) {
            return;
        }

        $policy->loadMissing('customer', 'quotation');
        $this->rememberReference($brand, $policy, 'brooms', 'policy', InboundValues::text($event->payload['brooms_policy_reference'] ?? null, 100));
        $this->rememberReference($brand, $policy, 'insurer', 'policy', InboundValues::text($event->payload['insurer_policy_number'] ?? null, 100));
        $this->rememberReference($brand, $policy->customer, 'brooms', 'customer', InboundValues::text($event->payload['brooms_customer_reference'] ?? null, 100));
        $this->rememberReference($brand, $policy->quotation, 'aggregator', 'quote', InboundValues::text($event->payload['aggregator_reference'] ?? null, 100));
    }

    private function rememberReference(Brand $brand, ?Model $model, string $system, string $type, ?string $externalId): void
    {
        if (! $model instanceof Model || $externalId === null) {
            return;
        }

        $existing = ExternalReference::withoutGlobalScopes()
            ->where('system', $system)
            ->where('external_type', $type)
            ->where('external_id', $externalId)
            ->exists();

        if ($existing) {
            return;
        }

        ExternalReference::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'referenceable_type' => $model::class,
            'referenceable_id' => $model->getKey(),
            'system' => $system,
            'external_type' => $type,
            'external_id' => $externalId,
        ]);
    }
}
