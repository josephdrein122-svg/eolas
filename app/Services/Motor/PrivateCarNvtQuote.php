<?php

namespace App\Services\Motor;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Integrations\Nvt\NvtClient;
use App\Integrations\Nvt\PrivateCarNvtLists;
use App\Integrations\Nvt\PrivateCarNvtMapper;
use App\Models\Insurer;
use App\Models\Quotation;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Services\ActivityRecorder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;

/**
 * Rates All Sport Private Car through NVT. It does not call Open GI or Taxi product TX.
 */
class PrivateCarNvtQuote
{
    public function __construct(
        private NvtClient $nvt,
        private PrivateCarNvtMapper $mapper,
        private PrivateCarNvtLists $lists,
        private ActivityRecorder $activity,
    ) {}

    /**
     * @return array{provider: string, ready: bool, open: bool, can_rate: bool, without_abi: bool, attempts: int, select_list: string, blockers: list<string>, missing: list<string>, uncertainties: list<string>, product_code: string, vehicle_type: string, source: string, unplaced: list<string>}
     */
    public function present(Quotation $quotation, ?User $user = null): array
    {
        $answers = $this->answers($quotation);
        $gaps = $this->mapper->configurationGaps();
        $missing = [];
        $unplaced = [];

        if ($gaps === []) {
            try {
                $mapped = $this->mapper->map($answers);
                $missing = $mapped['missing'];
                $unplaced = $mapped['unplaced'];
            } catch (InvalidArgumentException $exception) {
                $gaps[] = $exception->getMessage();
            }
        }

        return [
            'provider' => 'nvt',
            'ready' => $gaps === [] && $missing === [],
            'open' => true,
            'can_rate' => $user instanceof User && $user->hasPermission('integrations.uat-rate'),
            'without_abi' => false,
            'attempts' => 0,
            'select_list' => '',
            'blockers' => $gaps,
            'missing' => $missing,
            'uncertainties' => array_values(array_filter([$this->disclosure($answers['sporting_profession'] ?? null)])),
            'product_code' => trim((string) config('integrations.providers.nvt.private_car.product_code', '')),
            'vehicle_type' => trim((string) config('integrations.providers.nvt.private_car.vehicle_type', '')),
            'source' => trim((string) config('integrations.providers.nvt.private_car.source', '')),
            'intermediary' => trim((string) config('integrations.providers.nvt.private_car.intermediary', '')),
            'unplaced' => $unplaced,
        ];
    }

    /**
     * @return array{called: bool, message: string}
     */
    public function submitPublic(Quotation $quotation): array
    {
        abort_unless(app(PrivateCarProvider::class)->usesNvtRating($quotation->brand), 404);
        $key = 'g2i-nvt-public:'.sha1((string) request()->ip());

        if (RateLimiter::tooManyAttempts($key, 6)) {
            return ['called' => false, 'message' => 'Too many quotation requests were made from this connection. Wait a minute and try again. No further request was sent.'];
        }

        RateLimiter::hit($key, 60);

        return $this->submit($quotation, null, true);
    }

    public function applyTestPreset(Quotation $quotation): bool
    {
        if (! (bool) config('integrations.providers.nvt.private_car.test_preset', false) || ! app()->environment('local')) {
            return false;
        }

        $version = $quotation->latestVersion;

        if ($version === null || app(PrivateCarProvider::class)->questions($quotation->brand) !== 'nvt') {
            return false;
        }

        $proposal = is_array($version->proposal_data) ? $version->proposal_data : [];
        $risk = is_array($proposal['motor_risk'] ?? null) ? $proposal['motor_risk'] : [];
        $values = is_array($risk['values'] ?? null) ? $risk['values'] : [];
        $preset = [
            'cover_type' => '1',
            'voluntary_excess' => '250',
            'ncb_years' => '2',
            'ncb_protected' => 'no',
            'usage' => 'SDP',
            'annual_mileage' => '8000',
            'business_mileage' => '0',
            'driver_usage_frequency' => 'M',
            'licence_type' => 'F',
            'medical_condition' => 'no',
            'non_rta_convictions' => 'no',
            'insurance_refused' => 'no',
            'employment_status' => 'S',
            'occupation' => 'C13',
            'employers_business' => '253',
            'homeowner' => 'N3',
            'residents_since_birth' => 'no',
            'resident_date' => '2024-09-01',
            'smoker' => 'no',
            'children_under_16' => 'no',
            'keeper' => 'P',
            'owner' => 'P',
            'overnight_parking' => '1',
            'convictions' => 'no',
            'claims' => 'no',
        ];

        foreach ($preset as $key => $value) {
            if (trim((string) ($values[$key] ?? '')) === '') {
                $values[$key] = $value;
            }
        }

        $proposal['motor_risk'] = [...$risk, 'values' => $values];
        $proposal['nvt_test_preset'] = true;
        $version->proposal_data = $proposal;
        $version->save();

        return true;
    }

    /**
     * @return array{called: bool, message: string}
     */
    public function submit(Quotation $quotation, ?User $user = null, bool $public = false): array
    {
        if ($public) {
            abort_unless(app(PrivateCarProvider::class)->usesNvtRating($quotation->brand), 404);
        } else {
            abort_unless($user instanceof User && $user->hasPermission('integrations.uat-rate'), 403);
        }
        abort_unless($quotation->product?->code === 'private_car', 404);
        $quotation->loadMissing(['customer', 'latestVersion', 'product']);
        $version = $quotation->latestVersion;
        abort_if($version === null, 404);
        $lock = Cache::lock('private-car-nvt-quote-'.$version->id, 120);

        if (! $lock->get()) {
            return ['called' => false, 'message' => 'A rating request is already in progress for this version. No further request was sent.'];
        }

        try {
            $answers = $this->answers($quotation);
            $gaps = $this->mapper->configurationGaps();

            if ($gaps !== []) {
                return $this->finish($quotation, false, implode(' ', $gaps), $gaps);
            }

            try {
                $mapped = $this->mapper->map($answers);
            } catch (InvalidArgumentException $exception) {
                return $this->finish($quotation, false, $exception->getMessage(), [$exception->getMessage()]);
            }

            if ($mapped['missing'] !== []) {
                return $this->finish($quotation, false, implode(' ', $mapped['missing']).' No request was sent.', $mapped['missing']);
            }

            $response = $this->nvt->privateCarQuote($mapped['request']);

            if (($response['called'] ?? false) !== true) {
                $message = (string) ($response['message'] ?? 'NVT Private Car was not called. No request was sent.');

                return $this->finish($quotation, false, $message, [$message]);
            }

            $quotes = is_array($response['quotes'] ?? null) ? $response['quotes'] : [];

            if ($quotes === []) {
                $failure = (string) ($response['failure'] ?? 'technical');
                $failure = in_array($failure, ['timeout', 'connection', 'validation', 'technical'], true) ? $failure : 'technical';
                $this->storeFailure($version, $failure, (string) ($response['message'] ?? 'NVT did not return an insurer decision.'));

                $message = (string) ($response['message'] ?? 'NVT did not return an insurer decision.');

                return $this->finish($quotation, true, $message, [$message], $mapped['disclosure']);
            }

            foreach ($quotes as $quote) {
                if (is_array($quote)) {
                    $this->storeQuote($version, $quote, $mapped['disclosure']);
                }
            }

            $message = 'NVT returned these Private Car insurer results. They belong to this quotation version.';

            if (is_string($mapped['disclosure'])) {
                $message .= ' '.$mapped['disclosure'];
            }

            return $this->finish($quotation, true, $message, [$message], $mapped['disclosure']);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function answers(Quotation $quotation): array
    {
        $proposal = is_array($quotation->latestVersion?->proposal_data) ? $quotation->latestVersion->proposal_data : [];
        $risk = is_array($proposal['motor_risk'] ?? null) ? $proposal['motor_risk'] : [];
        $values = is_array($risk['values'] ?? null) ? $risk['values'] : [];
        $selections = is_array($risk['selections'] ?? null) ? $risk['selections'] : [];
        $vehicle = is_array($proposal['nvt_vehicle'] ?? null) ? $proposal['nvt_vehicle'] : [];
        $customer = $quotation->customer;
        $answers = $values;
        $answers['quote_reference'] = $quotation->reference;
        $answers['customer_reference'] = $customer?->reference;
        $answers['additional_driver_choice'] = $risk['additional_driver_choice'] ?? null;
        $vehicleConfirmed = ($values['vehicle_details_source'] ?? '') === 'lookup';
        $answers['nvt_abi_code'] = $vehicleConfirmed ? ($vehicle['abi_code'] ?? null) : null;
        $answers['abi_source'] = $vehicleConfirmed ? ($vehicle['source'] ?? null) : null;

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

        if ($vehicleConfirmed) {
            foreach (['seats', 'imported', 'left_hand_drive', 'transmission'] as $key) {
                if (trim((string) ($answers[$key] ?? '')) === '' && filled($vehicle[$key] ?? null)) {
                    $answers[$key] = $vehicle[$key];
                }
            }
        }

        foreach ([
            'occupation' => 'nvt_occupation_code',
            'employment_status' => 'nvt_employment_code',
            'employers_business' => 'nvt_employment_code',
            'cover_type' => 'nvt_cover_code',
            'licence_type' => 'nvt_licence_code',
            'usage' => 'nvt_usage_code',
            'owner' => 'nvt_owner_code',
            'keeper' => 'nvt_keeper_code',
            'overnight_parking' => 'nvt_kept_night_code',
            'daytime_parking' => 'nvt_kept_day_code',
            'gender' => 'nvt_sex_code',
            'title' => 'nvt_title_code',
            'marital_status' => 'nvt_marital_code',
            'homeowner' => 'nvt_homeowner_code',
            'driver_usage_frequency' => 'nvt_usage_frequency_code',
        ] as $selection => $target) {
            $chosen = $selections[$selection] ?? null;

            if (! is_array($chosen)) {
                continue;
            }

            if ($selection === 'employment_status') {
                $code = $chosen['nvt_code'] ?? null;
                $category = $this->lists->resolve('MainEmploymentCategory', $code, null, []);
                $answers[$category !== null ? 'nvt_employment_category_code' : 'nvt_employment_code'] = $code;
            } else {
                $answers[$target] = $chosen['nvt_code'] ?? null;
            }

            if (is_string($chosen['label'] ?? null) && trim($chosen['label']) !== '') {
                $labelKey = match ($selection) {
                    'cover_type' => 'cover_label',
                    'licence_type' => 'licence_label',
                    'employment_status' => 'employment_label',
                    'overnight_parking' => 'overnight_label',
                    default => $selection.'_label',
                };
                $answers[$labelKey] = $chosen['label'];
            }
        }

        return $answers;
    }

    /**
     * @param  list<string>  $reasons
     * @return array{called: bool, message: string}
     */
    private function finish(Quotation $quotation, bool $called, string $message, array $reasons = [], ?string $disclosure = null): array
    {
        try {
            $this->activity->record(
                $quotation,
                $called ? 'quote.rated' : 'quote.rating_blocked',
                $called ? 'NVT Private Car rating stored' : 'NVT Private Car rating unavailable',
                $quotation->customer_id,
                [
                    'called' => $called,
                    'provider' => 'nvt',
                    'product' => 'private_car',
                    'reasons' => array_values($reasons),
                    'disclosure' => $disclosure,
                ],
            );
        } catch (\Throwable $exception) {
            report($exception);
        }

        if ($called) {
            $version = $quotation->latestVersion;

            if ($version !== null && is_array($version->proposal_data) && array_key_exists('insurer_results_stale', $version->proposal_data)) {
                $proposal = $version->proposal_data;
                unset($proposal['insurer_results_stale']);
                $version->proposal_data = $proposal;
                $version->save();
            }
        }

        return ['called' => $called, 'message' => $message];
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    private function storeQuote(QuoteVersion $version, array $quote, ?string $disclosure): void
    {
        $status = (string) ($quote['status'] ?? 'unspecified');
        $outcome = $this->outcome($status);
        $name = (string) ($quote['insurer'] ?? 'Unknown insurer');
        $insurer = Insurer::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();

        $version->options()->create([
            'insurer_id' => $insurer?->id,
            'status' => $this->quoteStatus($outcome),
            'outcome' => $outcome,
            'provider' => 'nvt',
            'result_source' => 'uat',
            'reason_code' => $quote['reason_code'] ?? $quote['provider_status'] ?? null,
            'reason_text' => is_string($quote['reason'] ?? null) ? $quote['reason'] : null,
            'cover_type' => $quote['cover_type'] ?? null,
            'gross_premium' => $quote['premium'] ?? null,
            'ipt' => $quote['ipt'] ?? null,
            'fees' => $quote['fees'] ?? null,
            'total' => $outcome === InsurerOutcome::Quoted ? ($quote['premium'] ?? null) : null,
            'excess' => $quote['policy_excess'] ?? null,
            'compulsory_excess' => $quote['compulsory_excess'] ?? null,
            'voluntary_excess' => $quote['voluntary_excess'] ?? null,
            'currency' => 'GBP',
            'external_reference' => $quote['quote_id'] ?? null,
            'quoted_at' => now(),
            'expires_at' => $this->expiry(is_string($quote['expires_at'] ?? null) ? $quote['expires_at'] : null),
            'referral' => $outcome === InsurerOutcome::Referred ? array_filter([
                'instructions' => $quote['instructions'] ?? null,
            ]) : null,
            'response_data' => array_filter([
                'customer_visible' => $outcome === InsurerOutcome::Quoted,
                'diagnostic' => true,
                'insurer_name' => $name,
                'scheme' => $quote['scheme'] ?? null,
                'provider_status' => $quote['provider_status'] ?? null,
                'instructions' => $quote['instructions'] ?? null,
                'disclosure' => $disclosure,
                'nvt_quote_id' => $quote['nvt_quote_id'] ?? null,
                'transaction_id' => $quote['transaction_id'] ?? null,
                'source' => is_array($quote['source'] ?? null) && $quote['source'] !== [] ? $quote['source'] : null,
                'extra' => is_array($quote['extra'] ?? null) && $quote['extra'] !== [] ? $quote['extra'] : null,
            ], fn (mixed $value): bool => $value !== null && $value !== ''),
        ]);
    }

    private function storeFailure(QuoteVersion $version, string $failure, string $message): void
    {
        $outcome = match ($failure) {
            'timeout' => InsurerOutcome::Timeout,
            'validation' => InsurerOutcome::ValidationError,
            default => InsurerOutcome::TechnicalError,
        };

        $version->options()->create([
            'insurer_id' => null,
            'status' => QuoteStatus::Draft,
            'outcome' => $outcome,
            'provider' => 'nvt',
            'result_source' => 'uat',
            'reason_code' => $failure,
            'reason_text' => $message,
            'currency' => 'GBP',
            'quoted_at' => now(),
            'response_data' => [
                'customer_visible' => false,
                'diagnostic' => true,
                'insurer_name' => 'NVT',
                'failure' => $failure,
            ],
        ]);
    }

    private function outcome(string $status): InsurerOutcome
    {
        return match ($status) {
            'quoted' => InsurerOutcome::Quoted,
            'referred' => InsurerOutcome::Referred,
            'declined' => InsurerOutcome::Declined,
            'validation', 'validation_error', 'invalid' => InsurerOutcome::ValidationError,
            'timeout' => InsurerOutcome::Timeout,
            'error', 'failed', 'technical_error' => InsurerOutcome::TechnicalError,
            default => InsurerOutcome::Unavailable,
        };
    }

    private function quoteStatus(InsurerOutcome $outcome): QuoteStatus
    {
        return match ($outcome) {
            InsurerOutcome::Quoted => QuoteStatus::Quoted,
            InsurerOutcome::Referred => QuoteStatus::Referred,
            InsurerOutcome::Declined => QuoteStatus::Declined,
            default => QuoteStatus::Draft,
        };
    }

    private function expiry(?string $value): ?Carbon
    {
        if ($value === null || strtotime($value) === false) {
            return null;
        }

        return Carbon::parse($value);
    }

    private function disclosure(mixed $profession): ?string
    {
        $text = trim((string) $profession);

        if ($text === '' || in_array(strtolower($text), ['no', 'none', 'n'], true)) {
            return null;
        }

        return 'Sporting profession is stored on the quotation. NVT has no documented Private Car field for it, so it is not sent. The ordinary occupation is unchanged. This result is not a customer-ready offer until that disclosure is agreed.';
    }
}
