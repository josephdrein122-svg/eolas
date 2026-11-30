<?php

namespace App\Services\Quotes;

use App\Enums\QuoteStatus;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Motor\MotorJourneyAnswers;
use App\Services\Motor\MotorListOptions;
use App\Services\Motor\MotorRiskCatalogue;
use App\Services\Motor\MotorRiskProfile;
use App\Services\Motor\MotorRiskRecorder;
use App\Services\Motor\PrivateCarMarketJourney;
use App\Services\ReferenceGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Starts and updates an agent quotation. It does not call an insurer.
 */
class InternalQuoteWriter
{
    public function __construct(
        private ReferenceGenerator $references,
        private ActivityRecorder $activity,
        private InternalQuoteSections $sections,
        private MotorRiskRecorder $risk,
        private PrivateCarMarketJourney $market,
        private MotorJourneyAnswers $journey,
        private MotorListOptions $lists,
        private MotorRiskCatalogue $catalogue,
    ) {}

    public function start(Customer $customer, Product $product, bool $listedOnBrand = true): Quotation
    {
        $brand = $customer->brand;

        if ($brand === null || ($listedOnBrand && ! $brand->products()->whereKey($product->id)->wherePivot('is_active', true)->exists())) {
            throw ValidationException::withMessages([
                'product_id' => 'That product is not available for the selected broker.',
            ]);
        }

        return DB::transaction(function () use ($customer, $product, $brand): Quotation {
            $quotation = Quotation::query()->create([
                'brand_id' => $brand->id,
                'legal_entity_id' => $brand->legal_entity_id,
                'customer_id' => $customer->id,
                'product_id' => $product->id,
                'product_version_id' => $product->currentVersion()?->id,
                'reference' => $this->references->next($brand, 'quotation', 'QTE'),
                'status' => QuoteStatus::Draft,
                'source' => 'agent',
                'currency' => 'GBP',
                'current_step' => array_key_first($this->sections->forProduct($product->code)) ?: 'overview',
            ]);

            $quotation->versions()->create([
                'version_number' => 1,
                'status' => QuoteStatus::Draft,
                'proposal_data' => [
                    'origin' => 'agent',
                    'demonstration' => false,
                    'insurer_called' => false,
                ],
                'created_by' => auth()->id(),
            ]);

            $this->activity->record($quotation, 'quotation.created', 'An agent started quotation '.$quotation->reference.'. No insurer was contacted.', $customer->id, [
                'source' => 'agent',
                'product' => $product->code,
                'insurer_called' => false,
            ]);

            return $quotation;
        });
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<array<string, mixed>>  $drivers
     */
    public function save(Quotation $quotation, string $section, array $values, array $drivers = [], bool $revise = false, ?string $driverChoice = null, bool $removeDrivers = false, bool $enforceComplete = false): Quotation
    {
        abort_unless(in_array($quotation->source, ['agent', 'quote_buy'], true), 404);
        abort_unless($quotation->source === 'agent' || in_array($quotation->product?->code, ['taxi', 'private_car', 'home'], true), 404);
        abort_unless(in_array($quotation->status, [QuoteStatus::Draft, QuoteStatus::Referred], true), 422);

        $quotation->loadMissing(['product', 'latestVersion', 'brand']);
        $latest = $quotation->latestVersion;

        if ($quotation->source === 'quote_buy' && $latest !== null && ($latest->created_by === null || $latest->options()->exists())) {
            $revise = true;
        }
        $sections = $this->sections->forProduct((string) $quotation->product?->code, $quotation->brand, $section);
        abort_unless(array_key_exists($section, $sections), 404);

        $validated = Validator::make(
            ['risk' => $values, 'drivers' => $drivers],
            $this->rules($sections[$section]['fields']),
        )->validate();
        $incoming = is_array($validated['risk'] ?? null) ? $validated['risk'] : [];
        $drivers = is_array($validated['drivers'] ?? null) ? $validated['drivers'] : [];

        return DB::transaction(function () use ($quotation, $section, $sections, $incoming, $drivers, $revise, $driverChoice, $removeDrivers, $enforceComplete): Quotation {
            $previous = $quotation->latestVersion;
            abort_if($previous === null, 404);
            $before = $this->storedValues($quotation, $previous);

            if ($revise) {
                $next = new QuoteVersion([
                    'version_number' => $previous->version_number + 1,
                    'status' => QuoteStatus::Draft,
                    'proposal_data' => $previous->proposal_data ?? [],
                    'created_by' => auth()->id(),
                ]);
                $next->quotation()->associate($quotation);
                $next->save();
                $quotation->unsetRelation('latestVersion');
                $quotation->load('latestVersion');
                $this->market->supersede($quotation);
            }

            if ($enforceComplete && $quotation->product?->code === 'private_car') {
                $errors = $this->journey->completionErrors($section, array_merge($before, $incoming), $before, $quotation->brand);

                if ($errors !== []) {
                    throw ValidationException::withMessages($errors);
                }
            }

            $changed = $this->write($quotation, $section, $sections[$section]['fields'], $incoming, $drivers, $before, $driverChoice, $removeDrivers);
            $quotation->unsetRelation('latestVersion');
            $quotation->load('latestVersion');
            $quotation->current_step = $quotation->source === 'quote_buy' && $quotation->product?->code === 'private_car'
                ? 'result'
                : $section;

            if (filled($incoming['inception_date'] ?? null)) {
                $quotation->inception_date = $incoming['inception_date'];
            }
            $this->applyPrivateCarStatus($quotation);
            $quotation->save();

            $this->activity->record($quotation, $revise ? 'quote.requoted' : 'quote.draft_saved', $revise
                ? 'A new quotation version was saved from the agent workspace. Earlier insurer results stay on the previous version. No insurer was contacted.'
                : 'The agent saved this quotation section. No insurer was contacted.', $quotation->customer_id, [
                    'section' => $section,
                    'changed_fields' => $changed,
                    'insurer_called' => false,
                    'from_version' => $revise ? $previous->version_number : null,
                    'to_version' => $quotation->latestVersion?->version_number,
                ]);

            return $quotation->refresh();
        });
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, list<string>>
     */
    private function rules(array $fields): array
    {
        $rules = [
            'risk' => ['nullable', 'array'],
            'drivers' => ['nullable', 'array', 'max:4'],
            'drivers.*.name' => ['nullable', 'string', 'max:80'],
            'drivers.*.first_name' => ['nullable', 'string', 'max:40'],
            'drivers.*.surname' => ['nullable', 'string', 'max:40'],
            'drivers.*.date_of_birth' => ['nullable', 'date'],
        ];

        foreach ($fields as $field) {
            $rules['risk.'.$field['name']] = $field['rules'] ?? ['nullable'];
        }

        return $rules;
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $incoming
     * @param  list<array<string, mixed>>  $drivers
     * @param  array<string, mixed>  $before
     * @return list<string>
     */
    private function write(Quotation $quotation, string $section, array $fields, array $incoming, array $drivers, array $before, ?string $driverChoice = null, bool $removeDrivers = false): array
    {
        $stored = [];

        foreach ($fields as $field) {
            if (! array_key_exists($field['name'], $incoming)) {
                continue;
            }

            $value = $incoming[$field['name']];
            $stored[$field['name']] = is_string($value) ? trim($value) : $value;
        }

        $changed = [];

        foreach ($stored as $name => $value) {
            if ((string) ($before[$name] ?? '') !== (string) ($value ?? '')) {
                $changed[] = $name;
            }
        }

        if ($quotation->product?->code === 'private_car') {
            $merged = $this->journey->derive(array_merge($before, $stored), $before, $quotation->brand);
            $keptDrivers = $section === 'driver'
                ? $drivers
                : MotorRiskProfile::fromProposal('private_car', $quotation->latestVersion?->proposal_data ?? [])->additionalDrivers;
            $this->risk->save(
                $quotation->fresh(['latestVersion', 'product']) ?? $quotation,
                $merged,
                $keptDrivers,
                $section === 'driver' ? $driverChoice : null,
                $section === 'driver' && $removeDrivers,
            );

            return $changed;
        }

        $version = $quotation->latestVersion;
        abort_if($version === null, 404);
        $proposal = $version->proposal_data ?? [];

        if ($quotation->product?->code === 'home') {
            $existing = is_array($proposal['home_risk']['values'] ?? null) ? $proposal['home_risk']['values'] : [];
            $answers = is_array($proposal['answers'] ?? null) ? $proposal['answers'] : [];
            $sectionAnswers = is_array($answers[$section] ?? null) ? $answers[$section] : [];
            $answers[$section] = array_merge($sectionAnswers, $stored);
            $proposal['answers'] = $answers;
            $proposal['home_risk'] = [
                'product' => 'home',
                'values' => array_merge($existing, $stored),
                'rated' => false,
            ];
        } else {
            $existing = is_array($proposal['answers'][$section] ?? null) ? $proposal['answers'][$section] : [];
            $proposal['answers'][$section] = array_merge($existing, $stored);
        }

        $proposal['origin'] = 'agent';
        $proposal['insurer_called'] = false;
        $version->proposal_data = $proposal;
        $version->save();

        return $changed;
    }

    /**
     * @return array<string, mixed>
     */
    private function storedValues(Quotation $quotation, QuoteVersion $version): array
    {
        $proposal = $version->proposal_data ?? [];

        if ($quotation->product?->code === 'private_car') {
            return MotorRiskProfile::fromProposal('private_car', $proposal)->values;
        }

        if ($quotation->product?->code === 'home') {
            return is_array($proposal['home_risk']['values'] ?? null) ? $proposal['home_risk']['values'] : [];
        }

        $answers = is_array($proposal['answers'] ?? null) ? $proposal['answers'] : [];
        $flat = [];

        foreach ($answers as $section) {
            if (is_array($section)) {
                $flat = array_merge($flat, $section);
            }
        }

        return $flat;
    }

    private function applyPrivateCarStatus(Quotation $quotation): void
    {
        if ($quotation->product?->code !== 'private_car') {
            return;
        }

        $values = MotorRiskProfile::fromProposal('private_car', $quotation->latestVersion?->proposal_data ?? [])->values;
        $referred = ($values['convictions'] ?? null) === 'yes'
            || ($values['claims'] ?? null) === 'yes'
            || trim((string) ($values['disclosures'] ?? '')) !== '';
        $quotation->status = $referred ? QuoteStatus::Referred : QuoteStatus::Draft;
    }

    /**
     * @param  array{title?: string|null, first_name: string, last_name: string, email?: string|null, phone?: string|null}  $data
     */
    public function updateCustomer(Quotation $quotation, array $data): Customer
    {
        $customer = $quotation->customer;
        abort_if($customer === null, 404);
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        abort_unless(
            $user->can('update', $customer) || ($user->hasPermission('quotes.create') && $user->canAccessBrand($customer->brand_id)),
            403,
        );

        return DB::transaction(function () use ($quotation, $customer, $data): Customer {
            $title = $this->customerTitleLabel($quotation, trim((string) ($data['title'] ?? $customer->title ?? '')));
            $customer->fill([
                'title' => $title !== '' ? $title : null,
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'display_name' => trim(implode(' ', array_filter([
                    $title,
                    $data['first_name'],
                    $customer->middle_name,
                    $data['last_name'],
                ]))),
            ])->save();
            $this->syncOpenGiTitle($quotation, $title);
            $this->activity->record($customer, 'customer.updated', 'Customer details were corrected from the quotation. Historical rating requests were left unchanged.', $customer->id, [
                'quotation' => $quotation->reference,
            ]);
            $this->activity->record($quotation, 'quote.customer_updated', 'The customer details on this quotation were updated. Earlier transmitted rating requests were not rewritten.', $customer->id, [
                'customer' => $customer->reference,
            ]);

            return $customer->refresh();
        });
    }

    private function customerTitleLabel(Quotation $quotation, string $title): string
    {
        if ($title === '' || $quotation->product?->code !== 'private_car' || ! $quotation->brand) {
            return $title;
        }

        $field = collect($this->catalogue->fields('private_car'))->firstWhere('name', 'title');

        if (! is_array($field)) {
            return $title;
        }

        foreach ($this->lists->apply($quotation->brand, $field)['options'] ?? [] as $value => $label) {
            if (strcasecmp((string) $value, $title) === 0 || strcasecmp((string) $label, $title) === 0) {
                return (string) $label;
            }
        }

        return $title;
    }

    private function syncOpenGiTitle(Quotation $quotation, string $title): void
    {
        if ($quotation->product?->code !== 'private_car' || $title === '' || ! $quotation->brand) {
            return;
        }

        $version = $quotation->latestVersion;

        if ($version === null) {
            return;
        }

        $field = collect($this->catalogue->fields('private_car'))->firstWhere('name', 'title');

        if (! is_array($field)) {
            return;
        }

        $field = $this->lists->apply($quotation->brand, $field);
        $code = null;

        foreach ($field['options'] ?? [] as $value => $label) {
            if (strcasecmp((string) $value, $title) === 0 || strcasecmp((string) $label, $title) === 0) {
                $code = (string) $value;
                break;
            }
        }

        if ($code === null) {
            return;
        }

        $proposal = $version->proposal_data ?? [];
        $risk = is_array($proposal['motor_risk'] ?? null) ? $proposal['motor_risk'] : [];
        $values = is_array($risk['values'] ?? null) ? $risk['values'] : [];
        $values['title'] = $code;
        $selections = is_array($risk['selections'] ?? null) ? $risk['selections'] : [];
        $matched = $this->lists->selections($quotation->brand, ['title' => $code]);

        if (isset($matched['title']) && is_array($matched['title'])) {
            $selections['title'] = $matched['title'];
        }

        $risk['values'] = $values;
        $risk['selections'] = $selections;
        $proposal['motor_risk'] = $risk;
        $version->proposal_data = $proposal;
        $version->save();
    }
}
