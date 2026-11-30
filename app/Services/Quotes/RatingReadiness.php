<?php

namespace App\Services\Quotes;

use App\Enums\InsurerOutcome;
use App\Integrations\Nvt\NvtAnswerTranslator;
use App\Integrations\Nvt\NvtClient;
use App\Integrations\Nvt\NvtQuoteMapper;
use App\Models\Brand;
use App\Models\Quotation;

/**
 * Explains whether a saved quotation can be sent to its configured provider.
 * The same assessment is used for internal and public quotations. It does not submit a quotation.
 */
class RatingReadiness
{
    public function __construct(
        private RatingConfiguration $configuration,
        private NvtQuoteMapper $mapper,
        private NvtClient $nvt,
        private NvtAnswerTranslator $translator,
    ) {}

    /**
     * @return array{state: string, headline: string, detail: string, missing: list<string>, preview: array<string, mixed>|null, unplaced: list<string>, provider: string}
     */
    public function assess(Quotation $quotation, bool $contactProvider = true): array
    {
        $quotation->loadMissing(['brand', 'product', 'customer', 'latestVersion']);
        $loadedVersion = $quotation->latestVersion;

        if ($loadedVersion !== null && ! $loadedVersion->relationLoaded('options')) {
            $loadedVersion->load(['options' => function ($query): void {
                $query->select(['id', 'quote_version_id', 'result_source', 'expires_at', 'outcome']);
            }]);
        }
        $code = (string) $quotation->product?->code;
        $brand = $quotation->brand;
        $config = $brand instanceof Brand
            ? $this->configuration->forProduct($brand, $code)
            : [
                'provider' => 'Not configured',
                'state' => 'broker_not_authorised',
                'detail' => 'This broker is not authorised for this product. No request is sent.',
                'blockers' => ['This broker is not authorised for this product.'],
                'settings' => [],
            ];

        $missing = [];
        $preview = null;
        $unplaced = [];

        if ($code === 'taxi') {
            [$missing, $preview, $unplaced] = $this->taxiGaps($quotation, $contactProvider);
        }

        $state = (string) $config['state'];
        $detail = (string) $config['detail'];
        $version = $quotation->latestVersion;
        $options = $version?->options?->filter(
            fn ($option): bool => in_array($option->result_source, ['uat', 'production', 'fixture', 'mock'], true),
        );

        if ($options !== null && $options->isNotEmpty()) {
            $expired = $options->contains(fn ($option): bool => $option->expires_at !== null
                && $option->expires_at->isPast()
                && $option->outcome === InsurerOutcome::Quoted);
            $stored = $version->proposal_data['rating_request_hash'] ?? null;
            $hash = $this->fingerprint($quotation);

            if ($expired) {
                $state = 'quote_expired';
                $detail = 'A stored insurer quote on this version has passed its expiry. Save a new version before requesting again. The earlier results were not replaced.';
            } elseif (is_string($stored) && $stored !== '' && $stored !== $hash) {
                $state = 'rerate_required';
                $detail = 'The risk has changed since these insurer results were stored. Save a new version before requesting again. The earlier results were not replaced.';
            } else {
                $state = 'results_stored';
                $detail = 'Insurer results are stored on this version. They were not replaced.';
            }
        } elseif ($missing !== [] && in_array($state, ['configured', 'rating_disabled'], true)) {
            $state = 'missing_information';
            $detail = 'The quotation is missing answers required before a request can be sent.';

            if (! (bool) config('integrations.providers.nvt.quote_authorised', false)) {
                $detail .= ' Quotation submission is not authorised. No request is sent.';
            }
        } elseif ($state === 'configured' && $missing === []) {
            $state = 'ready_to_rate';
            $detail = 'The broker, provider and risk are ready. One request can be sent for this version.';
        }

        return [
            'state' => $state,
            'headline' => $this->headline($state),
            'detail' => $detail,
            'missing' => $missing,
            'preview' => $preview,
            'unplaced' => $unplaced,
            'provider' => (string) $config['provider'],
        ];
    }

    public function fingerprint(Quotation $quotation): string
    {
        return hash('sha256', (string) json_encode($this->answers($quotation)));
    }

    public function blockedMessage(string $state): string
    {
        return match ($state) {
            'missing_information' => 'The quotation is missing answers required before NVT can be asked. No request was sent.',
            'provider_not_configured' => 'Rating provider not configured. No request was sent.',
            'mapping_incomplete' => 'Provider mapping incomplete. No request was sent.',
            'rating_disabled' => 'Rating disabled. No request was sent.',
            'broker_not_authorised' => 'Broker not authorised for product. No request was sent.',
            'quote_expired' => 'Previous quote expired. No request was sent.',
            'rerate_required' => 'Re-rating required after a risk change. No request was sent.',
            'results_stored' => 'This version already has insurer results. Save a new version before requesting again. The earlier results were not replaced.',
            default => 'No request was sent.',
        };
    }

    /**
     * @return array{0: list<string>, 1: array<string, mixed>|null, 2: list<string>}
     */
    private function taxiGaps(Quotation $quotation, bool $contactProvider): array
    {
        $answers = $this->answers($quotation);
        $lists = $this->confirmedLists($contactProvider);
        $stripped = $this->translator->withoutUnverified($answers, $lists);
        $prepared = $this->translator->translate($stripped['answers'], $lists);
        $mapped = $this->mapper->map($prepared['answers'], $quotation->reference, 'FQT');
        $missing = [];

        foreach ($mapped['missing'] as $path) {
            $label = $this->labels()[$path] ?? $path;
            $named = false;

            foreach ($stripped['messages'] as $message) {
                if (str_starts_with($message, $label)) {
                    $named = true;
                }
            }

            if (! $named) {
                $missing[] = $label;
            }
        }

        foreach ($prepared['unresolved'] as $field) {
            $missing[] = ($this->answerLabels()[$field] ?? $field).' is not in the confirmed NVT list.';
        }

        foreach ($stripped['messages'] as $message) {
            $missing[] = $message;
        }

        if ($missing !== []) {
            return [$missing, null, $mapped['unplaced']];
        }

        $live = (string) config('integrations.providers.nvt.environment') === 'live';
        $quoteUrl = (string) config('integrations.providers.nvt.endpoints.'.($live ? 'live' : 'uat').'.quote');
        $host = parse_url($quoteUrl, PHP_URL_HOST);

        return [$missing, [
            'credentials' => 'withheld',
            'username' => 'withheld',
            'password' => 'withheld',
            'endpoint_host' => is_string($host) && $host !== '' ? $host : 'not configured',
            'environment' => $live ? 'production' : 'uat',
            'intermediary' => (string) config('integrations.providers.nvt.intermediary'),
            'credentials_reference' => 'not sent to NVT',
            'product_code' => (string) ($mapped['request']['Product'] ?? ''),
            'not_in_request' => $mapped['unplaced'],
            'request' => $this->redact($mapped['request']),
        ], $mapped['unplaced']];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function confirmedLists(bool $contactProvider): array
    {
        if (! (bool) config('integrations.providers.nvt.enabled', false)) {
            return [];
        }

        $types = array_values($this->translator->fields());
        $responses = $contactProvider
            ? $this->nvt->enumerations($types)
            : $this->nvt->cachedEnumerations($types);

        return $this->translator->listsFrom($responses);
    }

    /**
     * @return array<string, mixed>
     */
    private function answers(Quotation $quotation): array
    {
        $answers = [];

        foreach ($quotation->latestVersion?->proposal_data['answers'] ?? [] as $section) {
            if (is_array($section)) {
                $answers = array_merge($answers, $section);
            }
        }

        $customer = $quotation->customer;

        if (filled($customer?->title)) {
            $answers['title'] = $customer->title;
        }

        foreach ([
            'first_name' => $customer?->first_name,
            'last_name' => $customer?->last_name,
            'email' => $customer?->email,
            'phone' => $customer?->phone,
            'date_of_birth' => $customer?->date_of_birth?->toDateString(),
        ] as $key => $value) {
            if (trim((string) ($answers[$key] ?? '')) === '' && filled($value)) {
                $answers[$key] = $value;
            }
        }

        $answers['quote_reference'] = $quotation->reference;

        return $this->translator->prepare($answers);
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private function redact(array $value): array
    {
        $redacted = [];

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $redacted[$key] = $this->redact($item);

                continue;
            }

            $redacted[$key] = match ((string) $key) {
                'EmailAddress', 'TelephoneNumber', 'LicenceNumber', 'Forename', 'Surname', 'HouseName', 'Address1', 'Address2', 'Address3', 'Postcode', 'VehicleKeptPostcode', 'Registration' => 'withheld',
                'DateOfBirth' => is_string($item) && strlen($item) >= 4 ? substr($item, 0, 4) : 'withheld',
                default => $item,
            };
        }

        return $redacted;
    }

    private function headline(string $state): string
    {
        return match ($state) {
            'ready_to_rate' => 'Ready to rate',
            'missing_information' => 'Missing underwriting information',
            'provider_not_configured' => 'Rating provider not configured',
            'broker_not_authorised' => 'Broker not authorised for product',
            'mapping_incomplete' => 'Provider mapping incomplete',
            'rating_disabled' => 'Rating disabled',
            'quote_expired' => 'Previous quote expired',
            'rerate_required' => 'Re-rating required after a risk change',
            'results_stored' => 'Insurer results are stored on this version',
            default => 'Rating is not connected',
        };
    }

    /**
     * @return array<string, string>
     */
    private function answerLabels(): array
    {
        return [
            'cover_required' => 'Cover type',
            'usage' => 'Vehicle use',
            'ncb_earned_on' => 'No-claims bonus earned on',
            'keeper' => 'Registered keeper',
            'kept_overnight' => 'Where the vehicle is kept overnight',
            'licensing_authority' => 'Local licensing authority',
            'marital_status' => 'Marital status',
            'occupation' => 'Occupation',
            'licence_type' => 'Type of licence',
            'qualification_details' => 'Taxi qualification',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function labels(): array
    {
        return [
            'ExternalReference' => 'Quotation reference',
            'ExternalCustomerRef' => 'Quotation reference',
            'Source' => 'Quotation source',
            'Contact.HouseName' => 'Address line 1',
            'Contact.Address3' => 'Town or city',
            'Contact.Postcode' => 'Postcode',
            'Contact.EmailAddress' => 'Email',
            'Contact.TelephoneNumber' => 'Telephone',
            'Policies.0.CoverType' => 'Cover type',
            'Policies.0.VolXS' => 'Voluntary excess',
            'Policies.0.NCB' => 'Years of no-claims bonus',
            'Policies.0.NCBType' => 'No-claims bonus earned on',
            'Policies.0.NCBProtected' => 'No-claims bonus protection',
            'Policies.0.TaxiLicenceAuthority' => 'Local licensing authority',
            'Policies.0.InceptDate' => 'Cover start date',
            'Policies.0.PolicyUsages.0.Usage' => 'Vehicle use',
            'Policies.0.PolicyUsages.0.TotalMileage' => 'Total annual mileage',
            'Vehicles.0.VehicleKeptNight' => 'Where the vehicle is kept overnight',
            'Vehicles.0.VehicleKeptDay' => 'Where the vehicle is kept during the day',
            'Vehicles.0.VehicleABI' => 'ABI vehicle code',
            'Vehicles.0.Value' => 'Current value',
            'Vehicles.0.LeftHandDrive' => 'Right-hand drive',
            'Vehicles.0.Import' => 'Imported vehicle',
            'Vehicles.0.ManufacturedYear' => 'Year of registration',
            'Vehicles.0.Registration' => 'Registration number',
            'Vehicles.0.Seats' => 'Seats',
            'Vehicles.0.Keeper' => 'Registered keeper',
            'Vehicles.0.Owner' => 'Registered owner',
            'Drivers.0.LicenceNumber' => 'Driving licence number',
            'Drivers.0.LicenceFromDate' => 'Date the driving test was passed',
            'Drivers.0.LicenceType' => 'Type of licence',
            'Drivers.0.Person.Title' => 'Title',
            'Drivers.0.Person.Forename' => 'First name',
            'Drivers.0.Person.Surname' => 'Surname',
            'Drivers.0.Person.DateOfBirth' => 'Date of birth',
            'Drivers.0.Person.Sex' => 'Gender',
            'Drivers.0.Person.MaritalStatus' => 'Marital status',
            'Drivers.0.Person.ResidentDate' => 'UK resident since',
            'Drivers.0.Person.MainOccupation' => 'Occupation code',
            'Drivers.0.Person.MainEmployment' => 'Employment code',
            'Drivers.0.Person.MainEmploymentCategory' => 'Occupation',
            'CompanyDetails.0.LegalType' => 'Proposer legal type',
        ];
    }
}
