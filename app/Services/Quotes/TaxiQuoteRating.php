<?php

namespace App\Services\Quotes;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Integrations\Nvt\NvtAnswerTranslator;
use App\Integrations\Nvt\NvtClient;
use App\Models\Insurer;
use App\Models\Quotation;
use App\Models\QuoteVersion;
use App\Services\ActivityRecorder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Prepares one Taxi NewBusinessQuote through the existing NVT adapter.
 * It does not send a request unless quotation submission is authorised.
 */
class TaxiQuoteRating
{
    public function __construct(
        private NvtClient $nvt,
        private NvtAnswerTranslator $translator,
        private ActivityRecorder $activity,
        private RatingReadiness $readiness,
    ) {}

    /**
     * @return array{called: bool, message: string, missing: list<string>}
     */
    public function request(Quotation $quotation): array
    {
        abort_unless($quotation->product?->code === 'taxi', 404);
        abort_unless(in_array($quotation->status, [QuoteStatus::Draft, QuoteStatus::Referred], true), 422);

        $quotation->loadMissing(['customer', 'latestVersion.options']);
        $version = $quotation->latestVersion;
        abort_if($version === null, 404);

        if ($version->options->isNotEmpty()) {
            return $this->finish($quotation, false, 'This version already has insurer results. Save a new version before requesting again. The earlier results were not replaced.', []);
        }

        $assessment = $this->readiness->assess($quotation);

        if ($assessment['state'] !== 'ready_to_rate') {
            return $this->finish($quotation, false, $this->readiness->blockedMessage($assessment['state']), $assessment['missing'], 'quote.rating_blocked');
        }

        $lock = Cache::lock('quotation-rating-'.$version->id, 30);

        if (! $lock->get()) {
            return $this->finish($quotation, false, 'A rating request is already in progress for this version. No further request was sent.', [], 'quote.rating_blocked');
        }

        try {
            $version->unsetRelation('options');
            $version->load('options');

            if ($version->options->isNotEmpty()) {
                return $this->finish($quotation, false, 'This version already has insurer results. Save a new version before requesting again. The earlier results were not replaced.', []);
            }

            $answers = $this->answers($quotation);
            $response = $this->nvt->newBusinessQuote($answers, $quotation->reference, 'FQT');

            if (($response['called'] ?? false) !== true) {
                return $this->finish($quotation, false, (string) ($response['message'] ?? 'NVT quotation is not authorised. No request was sent.'), [], 'quote.rating_blocked');
            }

            $quotes = is_array($response['quotes'] ?? null) ? $response['quotes'] : [];
            $this->remember($quotation);

            if ($quotes === []) {
                $failure = (string) ($response['failure'] ?? 'technical');
                $failure = in_array($failure, ['timeout', 'connection', 'validation', 'technical'], true) ? $failure : 'technical';
                $this->storeFailure($version, $failure, (string) ($response['message'] ?? 'NVT did not return an insurer decision.'));

                return $this->finish($quotation, true, (string) ($response['message'] ?? 'NVT did not return an insurer decision.'), [], 'quote.rated');
            }

            foreach ($quotes as $quote) {
                if (is_array($quote)) {
                    $this->storeQuote($version, $quote);
                }
            }

            return $this->finish($quotation, true, 'NVT returned these insurer results. They belong to this quotation version.', [], 'quote.rated');
        } finally {
            $lock->release();
        }
    }

    private function remember(Quotation $quotation): void
    {
        $version = $quotation->latestVersion;

        if ($version === null) {
            return;
        }

        $proposal = $version->proposal_data ?? [];
        $proposal['rating_request_hash'] = $this->readiness->fingerprint($quotation);
        $version->proposal_data = $proposal;
        $version->save();
    }

    /**
     * @param  list<string>  $missing
     * @return array{called: bool, message: string, missing: list<string>}
     */
    private function finish(Quotation $quotation, bool $called, string $message, array $missing, string $event = 'quote.rating_blocked'): array
    {
        $this->activity->record($quotation, $event, $message, $quotation->customer_id, [
            'called' => $called,
            'missing' => $missing,
            'provider' => 'nvt',
            'product' => 'TX',
        ]);

        return ['called' => $called, 'message' => $message, 'missing' => $missing];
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
     * @param  array<string, mixed>  $quote
     */
    private function storeQuote(QuoteVersion $version, array $quote): void
    {
        $status = (string) ($quote['status'] ?? 'unspecified');
        $outcome = $this->outcome($status);
        $name = (string) ($quote['insurer'] ?? 'Unknown insurer');
        $insurer = Insurer::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();
        $reason = is_string($quote['reason'] ?? null) ? $quote['reason'] : null;

        $version->options()->create([
            'insurer_id' => $insurer?->id,
            'status' => $this->quoteStatus($outcome),
            'outcome' => $outcome,
            'provider' => 'nvt',
            'result_source' => config('integrations.providers.nvt.environment') === 'live' ? 'production' : 'uat',
            'reason_code' => $quote['reason_code'] ?? $quote['provider_status'] ?? null,
            'reason_text' => $reason,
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
                'customer_visible' => false,
                'insurer_name' => $name,
                'scheme' => $quote['scheme'] ?? null,
                'provider_status' => $quote['provider_status'] ?? null,
                'instructions' => $quote['instructions'] ?? null,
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
            'result_source' => config('integrations.providers.nvt.environment') === 'live' ? 'production' : 'uat',
            'reason_code' => $failure,
            'reason_text' => $message,
            'currency' => 'GBP',
            'quoted_at' => now(),
            'response_data' => [
                'customer_visible' => false,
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
}
