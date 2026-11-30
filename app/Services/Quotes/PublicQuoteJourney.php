<?php

namespace App\Services\Quotes;

use App\Enums\PaymentStatus;
use App\Enums\QuoteStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\Insurer;
use App\Models\Product;
use App\Models\Quotation;
use App\Services\ActivityRecorder;
use App\Services\Commercial\BrandProductChannels;
use App\Services\Commercial\ConfigurationSnapshot;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Services\Home\HomePublicDefinition;
use App\Services\Ingestion\IngestionCustomerResolver;
use App\Services\Motor\MotorJourneyAnswers;
use App\Services\Motor\MotorListOptions;
use App\Services\Motor\MotorRiskCatalogue;
use App\Services\Motor\PrivateCarNvtQuote;
use App\Services\Motor\PrivateCarProvider;
use App\Services\Motor\PrivateCarPublicDefinition;
use App\Services\Rating\RatingManager;
use App\Services\Rating\RatingResult;
use App\Services\ReferenceGenerator;
use App\Services\Sales\CustomerOfferGate;
use App\Support\Money;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PublicQuoteJourney
{
    public function __construct(
        private ReferenceGenerator $references,
        private IngestionCustomerResolver $customers,
        private RatingManager $rating,
        private ConfigurationSnapshot $configuration,
        private PrivateCarPublicDefinition $privateCar,
        private MotorListOptions $motorLists,
        private HomePublicDefinition $home,
        private MotorRiskCatalogue $motor,
        private BrandProductChannels $channels,
        private ActivityRecorder $activity,
        private RatingReadiness $readiness,
        private MotorJourneyAnswers $journeyAnswers,
        private QuotedCustomerPrice $prices,
        private CustomerOfferGate $offers,
    ) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function catalogue(): array
    {
        return config('quote.products', []);
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(string $code): array
    {
        if ($code === 'private_car') {
            $brand = $this->onlineBrand();
            abort_unless($this->channels->allowsPublicQuote($brand, 'private_car'), 404);

            return $this->motorLists->definition($brand, $this->privateCar->definition($brand));
        }

        if ($code === 'home') {
            $brand = $this->brand();
            abort_unless($this->channels->allowsPublicQuote($brand, 'home'), 404);

            return $this->home->definition($brand->name);
        }

        $definition = config('quote.products.'.$code);

        if (! is_array($definition) || ($definition['enabled'] ?? false) !== true) {
            abort(404);
        }

        $brand = $this->brand();
        abort_unless($this->channels->allowsPublicQuote($brand, $code), 404);

        return $definition;
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    public function begin(string $code, array $answers): string
    {
        $definition = $this->definition($code);
        $brand = $code === 'private_car' ? $this->onlineBrand() : $this->brand();
        $product = $this->product($brand, $code);
        Context::add('brand_id', $brand->id);

        $ordered = array_keys($definition['steps']);
        $first = $ordered[0];
        $token = Str::random(40);
        $stored = [$first => $answers];
        $steps = array_keys($this->visibleSteps($definition, $this->flatten($stored)));

        $quotation = Quotation::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'customer_id' => null,
            'product_id' => $product->id,
            'product_version_id' => $product->versions()->where('status', 'active')->orderByDesc('version')->value('id'),
            'reference' => $this->references->next($brand, 'quotation', 'QTE'),
            'status' => QuoteStatus::Draft,
            'source' => 'quote_buy',
            'payment_status' => PaymentStatus::NotRequested,
            'sales_channel' => 'public_website',
            'source_website' => url('/quote/'.$code),
            'inception_date' => $answers['inception_date'] ?? now()->toDateString(),
            'expiry_date' => now()->addYear()->toDateString(),
            'currency' => 'GBP',
            'current_step' => $steps[1] ?? $first,
            'resume_token_hash' => hash('sha256', $token),
            'resume_expires_at' => now()->addDays((int) config('quote.resume_days', 14)),
        ]);

        $quotation->versions()->create([
            'version_number' => 1,
            'status' => QuoteStatus::Draft,
            'proposal_data' => array_merge($this->proposal($code, $stored), [
                'commercial_configuration' => $this->configuration->capture($quotation),
            ]),
        ]);

        if (($steps[1] ?? null) === 'summary') {
            $this->rate($quotation, $code);
        }

        if ($code === 'private_car') {
            $this->activity->record($quotation, 'quote.started', 'Online Private Car quotation started. No insurer was contacted.', null, [
                'channel' => 'public_website',
                'insurer_called' => false,
            ]);
        }

        if ($code === 'home') {
            $this->activity->record($quotation, 'quote.started', 'Online Home quotation started. No insurer was contacted.', null, [
                'channel' => 'public_website',
                'insurer_called' => false,
            ]);
        }

        return $token;
    }

    public function resume(string $token): Quotation
    {
        $quotation = Quotation::withoutGlobalScopes()
            ->where('resume_token_hash', hash('sha256', $token))
            ->first();

        if (! $quotation instanceof Quotation) {
            abort(404);
        }

        if ($quotation->resume_expires_at !== null && $quotation->resume_expires_at->isPast()) {
            $quotation->status = QuoteStatus::Expired;
            $quotation->save();
            Context::add('brand_id', $quotation->brand_id);

            if ($quotation->product?->code === 'private_car' && ! Activity::withoutGlobalScopes()->where('subject_type', Quotation::class)->where('subject_id', $quotation->id)->where('event', 'quote.abandoned')->exists()) {
                $this->activity->record($quotation, 'quote.abandoned', 'The online quotation expired before it was finished.', $quotation->customer_id, [
                    'channel' => 'public_website',
                    'insurer_called' => false,
                ]);
            }

            throw new HttpException(410, 'This quotation has expired.');
        }

        Context::add('brand_id', $quotation->brand_id);

        return $quotation->load(['product', 'latestVersion.options.insurer', 'customer']);
    }

    public function ensureRated(Quotation $quotation): Quotation
    {
        if ($quotation->product?->code === 'taxi' && $quotation->current_step === 'summary') {
            $this->rate($quotation, 'taxi');
            $quotation->unsetRelation('latestVersion');
            $quotation->load('latestVersion.options.insurer');
        }

        return $quotation;
    }

    public function rerate(Quotation $quotation): Quotation
    {
        $code = $quotation->product?->code;

        if (! is_string($code) || $code === '') {
            return $quotation;
        }

        $version = $quotation->latestVersion;

        if ($version) {
            $proposal = $version->proposal_data ?? [];
            unset($proposal['rating_request_hash']);
            $version->proposal_data = $proposal;
            $version->save();
        }

        $this->rate($quotation->fresh(['latestVersion', 'product']) ?? $quotation, $code);

        return $quotation->fresh(['latestVersion.options.insurer', 'product', 'customer', 'policy']) ?? $quotation;
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    public function advance(Quotation $quotation, array $answers, string $direction): void
    {
        $code = $quotation->product->code;
        $definition = $this->definition($code);
        $proposal = $quotation->latestVersion?->proposal_data ?? [];
        $stored = is_array($proposal['answers'] ?? null) ? $proposal['answers'] : [];
        $current = $quotation->current_step ?: (string) array_key_first($definition['steps']);

        if ($direction === 'previous') {
            if ($answers !== []) {
                $stored[$current] = $answers;
            }
        } else {
            $stored[$current] = $answers;
            $step = $definition['steps'][$current] ?? [];
            $flat = $this->flatten($stored);

            if (($step['creates_customer'] ?? false) === true) {
                $this->attachCustomer($quotation, $flat, $proposal);
            }

            if ($answers['inception_date'] ?? null) {
                $quotation->inception_date = $answers['inception_date'];
            }
        }

        $steps = array_keys($this->visibleSteps($definition, $this->flatten($stored), $proposal));
        $index = array_search($current, $steps, true);
        $index = $index === false ? 0 : $index;
        $quotation->current_step = $direction === 'previous'
            ? $steps[max(0, $index - 1)]
            : $steps[min(count($steps) - 1, $index + 1)];

        $quotation->resume_expires_at = now()->addDays((int) config('quote.resume_days', 14));
        $quotation->save();

        $version = $quotation->latestVersion;
        $payload = $this->proposal($code, $stored, $proposal);

        if ($version) {
            $version->proposal_data = $payload;
            $version->save();
        }

        if ($direction !== 'previous' && $quotation->current_step === 'summary') {
            $this->rate($quotation->fresh(['latestVersion', 'product']) ?? $quotation, $code);
        }

        if ($code === 'private_car' && $direction !== 'previous') {
            $this->activity->record($quotation, 'quote.step', 'Online Private Car step saved.', $quotation->customer_id, [
                'step' => $quotation->current_step,
                'insurer_called' => false,
            ]);

            if ($quotation->current_step === 'result') {
                $this->concludePrivateCar($quotation->fresh(['latestVersion', 'product']) ?? $quotation);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $answers
     * @return array<string, array<string, mixed>>
     */
    public function visibleSteps(array $definition, array $answers, array $proposal = []): array
    {
        $selectedInsurer = strtolower((string) ($proposal['selection']['insurer'] ?? ''));
        $steps = [];

        foreach ($definition['steps'] as $key => $step) {
            if (isset($step['when']) && ($answers[$step['when']['field']] ?? null) !== $step['when']['value']) {
                continue;
            }

            if ($key === 'review' && $selectedInsurer === '') {
                continue;
            }

            if ($key === 'payment' && ! str_contains($selectedInsurer, 'eridge')) {
                continue;
            }

            $steps[$key] = $step;
        }

        return $steps;
    }

    public function selectResult(Quotation $quotation, int $index): void
    {
        if ($quotation->current_step !== 'summary') {
            abort(422);
        }

        $version = $quotation->latestVersion;
        $results = $version?->proposal_data['insurer_results'] ?? [];
        $result = is_array($results) ? ($results[$index] ?? null) : null;

        if (! is_array($result) || ($result['status'] ?? '') !== 'quoted' || ! is_numeric($result['premium'] ?? null) || (float) $result['premium'] <= 0) {
            abort(422);
        }

        $proposal = $version->proposal_data ?? [];
        $priced = $this->prices->forStoredResult($quotation, $result);

        $blocked = ($priced['selection_blocked'] ?? ($priced['referral'] ?? false)) === true;

        if (($priced['excluded'] ?? false) === true || $blocked) {
            abort(422);
        }
        $proposal['selection'] = [
            'index' => $index,
            'insurer' => (string) ($result['insurer'] ?? ''),
            'scheme' => (string) ($result['scheme'] ?? ''),
            'premium' => (string) $priced['customer_total'],
            'insurer_premium' => (string) ($priced['original_total'] ?? $result['premium']),
            'adjustment_label' => $priced['adjustment_label'] ?? null,
            'voluntary_excess' => $result['voluntary_excess'] ?? null,
            'policy_excess' => $result['policy_excess'] ?? null,
            'quote_reference' => $result['quote_reference'] ?? null,
            'result_source' => $result['result_source'] ?? null,
            'demonstration' => ($proposal['demonstration'] ?? false) === true,
        ];
        $version->proposal_data = $proposal;
        $version->save();
        $quotation->current_step = 'review';
        $quotation->save();
    }

    public function canBuy(Quotation $quotation): bool
    {
        $proposal = $quotation->latestVersion?->proposal_data ?? [];
        $selection = is_array($proposal['selection'] ?? null) ? $proposal['selection'] : [];

        if (($proposal['demonstration'] ?? false) === true || ($selection['demonstration'] ?? false) === true) {
            return false;
        }

        if (in_array($selection['result_source'] ?? null, ['fixture', 'mock'], true)) {
            return false;
        }

        return str_contains(strtolower((string) ($selection['insurer'] ?? '')), 'eridge');
    }

    public function beginPurchase(Quotation $quotation): void
    {
        if ($quotation->current_step !== 'review' || ! $this->canBuy($quotation)) {
            abort(422);
        }

        $this->offers->assertSettled($quotation);
        $quotation->current_step = 'payment';
        $quotation->save();
    }

    /**
     * @param  array{frequency: string, cardholder: string, card_last4: string, payable: string}  $payment
     */
    public function recordSimulatedPurchase(Quotation $quotation, array $payment): void
    {
        if ($quotation->current_step !== 'payment' || ! $this->canBuy($quotation)) {
            abort(422);
        }

        $this->offers->assertSettled($quotation);
        $version = $quotation->latestVersion;
        abort_if($version === null, 404);
        $proposal = $version->proposal_data ?? [];
        $proposal['simulated_payment'] = [
            'provider' => 'worldpay_simulation',
            'status' => 'simulated_accepted',
            'frequency' => $payment['frequency'],
            'premium' => (string) ($proposal['selection']['premium'] ?? ''),
            'payable' => $payment['payable'],
            'cardholder' => $payment['cardholder'],
            'card_last4' => $payment['card_last4'],
            'open_gi' => 'not_sent',
            'recorded_at' => now()->toIso8601String(),
        ];
        $version->proposal_data = $proposal;
        $version->save();
    }

    /**
     * @return array<string, mixed>
     */
    public function answersFor(Quotation $quotation): array
    {
        $proposal = $quotation->latestVersion?->proposal_data ?? [];
        $stored = is_array($proposal['answers'] ?? null) ? $proposal['answers'] : [];

        return $this->flatten($stored);
    }

    /**
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public function flatten(array $stored): array
    {
        $flat = [];

        foreach ($stored as $answers) {
            if (is_array($answers)) {
                $flat = array_merge($flat, $answers);
            }
        }

        return $flat;
    }

    public function moveTo(Quotation $quotation, string $target): void
    {
        $definition = $this->definition($quotation->product->code);
        $proposal = $quotation->latestVersion?->proposal_data ?? [];
        $steps = array_keys($this->visibleSteps($definition, $this->answersFor($quotation), is_array($proposal) ? $proposal : []));
        $currentIndex = array_search($quotation->current_step, $steps, true);
        $targetIndex = array_search($target, $steps, true);

        if ($currentIndex === false || $targetIndex === false || $targetIndex >= $currentIndex) {
            abort(422);
        }

        $quotation->current_step = $target;
        $quotation->save();
    }

    public function reserve(Quotation $quotation): void
    {
        $definition = $this->definition($quotation->product->code);

        if (($definition['outcome'] ?? 'buy') !== 'reserve' || $quotation->current_step !== 'review') {
            abort(422);
        }

        $version = $quotation->latestVersion;
        $proposal = $version?->proposal_data ?? [];
        $proposal['reservation'] = [
            'status' => 'callback_requested',
            'requested_at' => now()->toIso8601String(),
        ];

        if ($version) {
            $version->proposal_data = $proposal;
            $version->save();
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $stored
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    private function proposal(string $code, array $stored, array $existing = []): array
    {
        $flat = [];

        foreach ($stored as $answers) {
            $flat = array_merge($flat, $answers);
        }

        $summary = trim(implode(' ', array_filter([
            $flat['registration'] ?? null,
            $flat['make'] ?? null,
            $flat['model'] ?? null,
            $flat['venue_name'] ?? null,
        ])));

        $payload = array_merge($existing, [
            'product' => $code,
            'answers' => $stored,
            'risk_summary' => $summary !== '' ? $summary : null,
            'registration' => $flat['registration'] ?? ($existing['registration'] ?? null),
            'make' => $flat['make'] ?? ($existing['make'] ?? null),
            'model' => $flat['model'] ?? ($existing['model'] ?? null),
            'cover_type' => $flat['cover_type'] ?? ($existing['cover_type'] ?? null),
            'purchase_price' => isset($flat['purchase_price']) ? Money::of($flat['purchase_price']) : ($existing['purchase_price'] ?? null),
            'purchase_date' => $flat['purchase_date'] ?? ($existing['purchase_date'] ?? null),
            'fuel' => $flat['fuel'] ?? ($existing['fuel'] ?? null),
            'demonstration' => true,
        ]);

        if ($code === 'private_car') {
            $previousRisk = is_array($existing['motor_risk'] ?? null) ? $existing['motor_risk'] : [];
            $previousValues = is_array($previousRisk['values'] ?? null) ? $previousRisk['values'] : [];
            $values = [];

            foreach ($this->motor->fields('private_car') as $field) {
                $value = $flat[$field['name']] ?? ($previousValues[$field['name']] ?? null);
                $values[$field['name']] = is_string($value) ? trim($value) : $value;
            }

            $brandId = Context::get('brand_id');
            $brand = is_string($brandId) ? Brand::query()->find($brandId) : null;

            if ($brand instanceof Brand) {
                $values = $this->motorLists->keepStored($brand, $previousValues, $values);
            }

            $values = $this->journeyAnswers->derive($values, $previousValues, $brand instanceof Brand ? $brand : null);

            if ($brand instanceof Brand) {
                foreach ($stored as $stepKey => $stepAnswers) {
                    if (! is_array($stepAnswers)) {
                        continue;
                    }

                    foreach ($values as $name => $value) {
                        if (! array_key_exists($name, $stepAnswers)) {
                            continue;
                        }

                        $posted = $stepAnswers[$name];
                        $postedBlank = $posted === null || (is_string($posted) && trim($posted) === '');

                        if ($postedBlank && $value !== null && $value !== '') {
                            $stored[$stepKey][$name] = $value;
                        }

                        if ($value === null && ! $postedBlank) {
                            $stored[$stepKey][$name] = null;
                        }
                    }

                    if (array_key_exists('annual_mileage', $stepAnswers)) {
                        $stored[$stepKey]['private_mileage'] = $values['private_mileage'] ?? null;
                        $stored[$stepKey]['business_mileage'] = $values['business_mileage'] ?? null;
                    }
                }
            }

            $snapshot = json_decode((string) ($values['vehicle_lookup_snapshot'] ?? ''), true);
            $vehicleConfirmed = ($values['vehicle_details_source'] ?? '') === 'lookup';

            if (! $vehicleConfirmed) {
                unset($payload['nvt_vehicle']);
            } elseif ($brand instanceof Brand && app(PrivateCarProvider::class)->usesNvtVehicle($brand) && is_array($snapshot)) {
                $abi = trim((string) ($snapshot['nvt_abi_code'] ?? ''));

                if ($abi !== '') {
                    $payload['nvt_vehicle'] = [
                        'provider' => 'nvt',
                        'operation' => 'vehicle_lookup',
                        'source' => 'nvt',
                        'abi_code' => $abi,
                        'make' => $snapshot['make'] ?? ($values['make'] ?? null),
                        'model' => $snapshot['model'] ?? ($values['model'] ?? null),
                        'year' => $snapshot['year'] ?? ($values['year'] ?? null),
                        'engine_size' => $snapshot['engine_size'] ?? ($values['engine_size'] ?? null),
                        'fuel' => $snapshot['fuel'] ?? null,
                        'transmission' => $snapshot['transmission'] ?? null,
                        'body' => $snapshot['body'] ?? null,
                        'doors' => $snapshot['doors'] ?? null,
                        'seats' => $snapshot['seats'] ?? null,
                        'imported' => $snapshot['imported'] ?? null,
                        'left_hand_drive' => $snapshot['left_hand_drive'] ?? null,
                        'vehicle_class' => $snapshot['vehicle_class'] ?? null,
                        'colour' => $snapshot['colour'] ?? null,
                    ];
                }
            }

            $payload['answers'] = $stored;
            $choice = $flat['additional_driver_choice'] ?? ($previousRisk['additional_driver_choice'] ?? null);
            $choice = in_array($choice, ['yes', 'no'], true) ? $choice : null;
            $drivers = is_array($previousRisk['additional_drivers'] ?? null) ? $previousRisk['additional_drivers'] : [];
            $first = trim((string) ($flat['additional_driver_first_name'] ?? ''));
            $surname = trim((string) ($flat['additional_driver_surname'] ?? ''));
            $driverDate = trim((string) ($flat['additional_driver_date_of_birth'] ?? ''));

            if ($choice === 'yes' && ($first !== '' || $surname !== '' || $driverDate !== '')) {
                $slot = [
                    'first_name' => $first,
                    'surname' => $surname,
                    'name' => trim($first.' '.$surname),
                    'date_of_birth' => $driverDate !== '' ? $driverDate : (string) ($drivers[0]['date_of_birth'] ?? ''),
                ];

                if ($drivers === []) {
                    $drivers = [$slot];
                } else {
                    $drivers[0] = array_merge($drivers[0], $slot);
                }
            }

            $payload['motor_risk'] = [
                'product' => 'private_car',
                'values' => $values,
                'selections' => $brand instanceof Brand ? $this->motorLists->selections($brand, $values) : [],
                'additional_drivers' => $drivers,
                'additional_driver_choice' => $choice,
                'nvt_product' => null,
            ];
        }

        if ($code === 'home') {
            $payload['home_risk'] = [
                'product' => 'home',
                'values' => $flat,
                'rated' => false,
            ];
            $payload['insurer_called'] = false;
            $payload['demonstration'] = false;
        }

        return $payload;
    }

    private function concludePrivateCar(Quotation $quotation): void
    {
        $flat = $this->answersFor($quotation);
        $referred = ($flat['convictions'] ?? null) === 'yes'
            || ($flat['claims'] ?? null) === 'yes'
            || trim((string) ($flat['disclosures'] ?? '')) !== '';
        $quotation->status = $referred ? QuoteStatus::Referred : QuoteStatus::Draft;
        $quotation->save();

        $version = $quotation->latestVersion;

        if ($version) {
            $proposal = $version->proposal_data ?? [];
            $providers = app(PrivateCarProvider::class);
            $quotation->loadMissing('brand');

            if ($providers->usesNvtRating($quotation->brand) && ! $referred) {
                $rated = app(PrivateCarNvtQuote::class)->submitPublic($quotation->fresh(['brand', 'customer', 'latestVersion', 'product']) ?? $quotation);
                $proposal['rating_notice'] = $rated['message'];
                $proposal['open_gi'] = 'not_sent';
                $version = $quotation->fresh('latestVersion')?->latestVersion ?? $version;
                $proposal = array_merge($version->proposal_data ?? [], ['rating_notice' => $rated['message'], 'open_gi' => 'not_sent']);
            } else {
                $proposal['rating_notice'] = $providers->rating($quotation->brand) === 'nvt'
                    ? 'NVT rating is not available for this brand yet. No premium was calculated.'
                    : 'Private Car rating is not connected. No premium was calculated.';
                $proposal['open_gi'] = 'not_sent';
                $version->gross_premium = null;
                $version->total = null;
            }

            $version->status = $quotation->status;
            $version->proposal_data = $proposal;
            $version->save();
        }

        $this->activity->record(
            $quotation,
            $referred ? 'quote.referred' : 'quote.awaiting_rating',
            $referred
                ? 'The online quotation needs an agent because of convictions, claims, or a disclosure. No insurer was contacted.'
                : 'The online quotation is complete. Rating is not connected, so no premium was calculated.',
            $quotation->customer_id,
            ['insurer_called' => false, 'open_gi' => 'not_sent'],
        );
    }

    /**
     * @param  array<string, mixed>  $answers
     * @param  array<string, mixed>  $proposal
     */
    private function attachCustomer(Quotation $quotation, array $answers, array &$proposal): void
    {
        $brand = Brand::query()->findOrFail($quotation->brand_id);
        $incoming = [
            'title' => $answers['title'] ?? null,
            'first_name' => $answers['first_name'] ?? null,
            'last_name' => $answers['last_name'] ?? null,
            'email' => $answers['email'] ?? null,
            'phone' => $answers['phone'] ?? null,
            'date_of_birth' => $answers['date_of_birth'] ?? null,
            'address' => [
                'line_1' => $answers['address_line_1'] ?? null,
                'line_2' => $answers['address_line_2'] ?? null,
                'city' => $answers['city'] ?? null,
                'postcode' => $answers['postcode'] ?? null,
            ],
        ];

        if ($quotation->customer_id === null) {
            $resolved = $this->customers->resolve($brand, $incoming);
            $quotation->customer_id = $resolved['customer']->id;
            $proposal['customer_created'] = $resolved['created'];

            return;
        }

        if (($proposal['customer_created'] ?? false) !== true) {
            return;
        }

        $quotation->customer?->update([
            'title' => $incoming['title'],
            'first_name' => $incoming['first_name'],
            'last_name' => $incoming['last_name'],
            'email' => $incoming['email'],
            'phone' => $incoming['phone'],
            'date_of_birth' => $incoming['date_of_birth'],
            'display_name' => trim(($incoming['first_name'] ?? '').' '.($incoming['last_name'] ?? '')),
        ]);
    }

    private function rate(Quotation $quotation, string $code): void
    {
        $version = $quotation->latestVersion;

        if (! $version) {
            return;
        }

        $flat = [];

        foreach ($version->proposal_data['answers'] ?? [] as $answers) {
            if (is_array($answers)) {
                $flat = array_merge($flat, $answers);
            }
        }

        $flat['quote_reference'] = $quotation->reference;
        $flat['rating_version'] = 'fqt-working-defaults-1';
        $hash = hash('sha256', (string) json_encode($flat));
        $storedResults = $version->proposal_data['insurer_results'] ?? null;

        if (($version->proposal_data['rating_request_hash'] ?? null) === $hash && is_array($storedResults) && $storedResults !== []) {
            return;
        }

        if ($code === 'taxi' && (bool) config('integrations.providers.nvt.enabled', false)) {
            $assessment = $this->readiness->assess($quotation->fresh(['brand', 'product', 'customer', 'latestVersion.options']) ?? $quotation);

            if ($assessment['state'] !== 'ready_to_rate') {
                $proposal = $version->proposal_data ?? [];
                $proposal['rating_notice'] = $assessment['headline'].'. The quotation is saved and no price has been calculated.';

                if (! is_array($proposal['insurer_results'] ?? null) || $proposal['insurer_results'] === []) {
                    $proposal['rate_label'] = $proposal['rating_notice'];
                    $proposal['demonstration'] = false;
                    $proposal['insurer_results'] = [];
                }

                $version->proposal_data = $proposal;
                $version->save();

                return;
            }
        }

        $result = $this->rating->for($code)->quote($flat);

        if (! $result->retrieved) {
            $proposal = $version->proposal_data ?? [];
            unset($proposal['rating_request_hash']);
            $proposal['rating_notice'] = $result->label;
            $version->proposal_data = $proposal;
            $version->save();

            return;
        }

        $panel = $result->insurerResults !== [] ? $result->insurerResults : $result->options;
        $hasQuoted = false;
        $hasReferred = false;

        foreach ($panel as $option) {
            $optionStatus = (string) ($option['status'] ?? '');

            if ($optionStatus === 'quoted') {
                $hasQuoted = true;
            } elseif ($optionStatus === 'referred') {
                $hasReferred = true;
            }
        }

        $status = match (true) {
            $hasQuoted => QuoteStatus::Quoted,
            $hasReferred => QuoteStatus::Referred,
            $panel !== [] => QuoteStatus::Declined,
            $result->total !== null => QuoteStatus::Quoted,
            default => QuoteStatus::Referred,
        };

        $version->fill([
            'status' => $status,
            'gross_premium' => $result->net,
            'net_premium' => $result->net,
            'commission' => $result->commission,
            'ipt' => $result->ipt,
            'fees' => $result->fees,
            'total' => $result->total,
            'proposal_data' => array_merge($version->proposal_data ?? [], [
                'demonstration' => $result->demonstration,
                'rate_label' => $result->label,
                'discount' => $result->discount,
                'rating_request_hash' => $hash,
                'rating_notice' => null,
                'panel_addons' => $result->addons,
                'insurer_results' => $this->insurerResults($result),
            ]),
        ]);
        $version->save();

        $version->options()->delete();

        foreach ($result->options as $option) {
            $insurer = Insurer::query()->where('code', $option['insurer_code'])->first();

            if (! $insurer) {
                continue;
            }

            $version->options()->create([
                'insurer_id' => $insurer->id,
                'status' => $option['status'],
                'gross_premium' => $option['net'],
                'ipt' => $option['ipt'],
                'fees' => $option['fees'],
                'total' => $option['total'],
                'currency' => 'GBP',
                'response_data' => [
                    'demonstration' => true,
                    'note' => $option['note'],
                    'net' => $option['net'],
                    'commission' => $option['commission'],
                    'ipt' => $option['ipt'],
                    'fees' => $option['fees'],
                    'discount' => $option['discount'],
                    'total' => $option['total'],
                ],
                'quoted_at' => now(),
            ]);
        }

        $quotation->status = $status;
        $quotation->purchase_status = null;
        $quotation->payment_status = PaymentStatus::NotRequested;
        $quotation->save();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function insurerResults(RatingResult $result): array
    {
        if ($result->insurerResults !== []) {
            return $result->insurerResults;
        }

        $results = [];

        foreach ($result->options as $option) {
            $insurer = Insurer::query()->where('code', $option['insurer_code'])->first();
            $results[] = [
                'insurer' => $insurer?->name ?? $option['insurer_code'],
                'insurer_code' => $option['insurer_code'],
                'status' => $option['status'],
                'result_source' => $result->demonstration ? 'mock' : ($option['result_source'] ?? null),
                'premium' => $option['total'],
                'scheme' => null,
                'quote_reference' => null,
                'voluntary_excess' => null,
                'policy_excess' => null,
                'note' => $option['note'],
                'extra' => [],
            ];
        }

        return $results;
    }

    private function brand(): Brand
    {
        return Brand::query()->where('code', config('quote.brand_code', 'RIV'))->firstOrFail();
    }

    private function onlineBrand(): Brand
    {
        $brandId = Context::get('brand_id');
        $brand = is_string($brandId) ? Brand::query()->find($brandId) : null;

        if (! $brand instanceof Brand || ! in_array($brand->code, ['RIV', 'HBR', 'G2I'], true)) {
            abort(404);
        }

        $this->product($brand, 'private_car');

        return $brand;
    }

    private function product(Brand $brand, string $code): Product
    {
        $product = Product::query()->where('code', $code)->first();

        if (! $product || ! $brand->products()->whereKey($product->id)->wherePivot('is_active', true)->exists()) {
            abort(404);
        }

        return $product;
    }
}
