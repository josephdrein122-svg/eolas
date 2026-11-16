<?php

namespace App\Services\Motor;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Integrations\HostedQuotes\HostedQuotesClient;
use App\Integrations\HostedQuotes\HostedQuotesException;
use App\Integrations\HostedQuotes\HostedQuotesExchange;
use App\Integrations\HostedQuotes\HostedQuotesMotorQuotePermit;
use App\Integrations\HostedQuotes\HostedQuotesRequestXml;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Models\Brand;
use App\Models\Insurer;
use App\Models\MotorQuoteAttempt;
use App\Models\Quotation;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Services\ActivityRecorder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Diagnostic UAT Motor getQuote for an authorised administrator.
 * Each click records a new attempt on the current version and does not replace an earlier response.
 */
class MotorDiagnosticQuote
{
    public function __construct(
        private MotorQuotePreparation $preparation,
        private HostedQuotesSettings $settings,
        private HostedQuotesRequestXml $requests,
        private HostedQuotesMotorQuotePermit $permit,
        private HostedQuotesClient $client,
        private HostedQuotesExchange $exchange,
        private ActivityRecorder $activity,
        private OpenGiEnumerationReadiness $readiness,
    ) {}

    /**
     * @return array{
     *     ready: bool,
     *     open: bool,
     *     can_rate: bool,
     *     synthetic: bool,
     *     without_abi: bool,
     *     attempts: int,
     *     select_list: string,
     *     schema_valid: ?bool,
     *     blockers: list<string>,
     *     missing: list<string>,
     *     uncertainties: list<string>,
     *     environment: string,
     *     live_submission: bool
     * }
     */
    public function present(Quotation $quotation, ?User $user = null): array
    {
        $quotation->loadMissing(['brand', 'latestVersion']);
        $built = $this->built($quotation);
        $withoutAbi = $built['sendable'] || ($built['schema_valid'] ?? null) !== true
            ? $built
            : $this->built($quotation, true);
        $open = $this->settings->uatDiagnosticRatingEnabled()
            || ($this->settings->environment() === 'live' && $this->settings->addressesMatch());
        $versionId = $quotation->latestVersion?->id;
        $abiOnly = ! $built['sendable']
            && $withoutAbi['sendable']
            && $this->onlyAbiBlocked($built['blockers'], $withoutAbi['blockers']);

        return [
            'ready' => $built['sendable'],
            'open' => $open,
            'can_rate' => $open && $user instanceof User && $user->hasPermission('integrations.uat-rate'),
            'synthetic' => $this->synthetic($quotation),
            'without_abi' => $abiOnly,
            'attempts' => is_string($versionId)
                ? MotorQuoteAttempt::query()->where('quote_version_id', $versionId)->count()
                : 0,
            'select_list' => $quotation->brand instanceof Brand ? $this->settings->privateCarSelectList() : '',
            'schema_valid' => $built['schema_valid'],
            'blockers' => $built['blockers'],
            'missing' => $built['missing'],
            'uncertainties' => $built['uncertainties'],
            'environment' => $this->settings->environment(),
            'live_submission' => $this->settings->liveQuoteSubmissionAuthorised(),
        ];
    }

    /**
     * A separate permit is not required. This does not send a request.
     *
     * @return array{authorised: bool, message: string}
     */
    public function authorise(Quotation $quotation, User $user): array
    {
        abort_unless($user->hasPermission('integrations.uat-rate'), 403);

        return [
            'authorised' => false,
            'message' => 'A separate permit is not required. Get Quote sends the diagnostic request. No request was sent.',
        ];
    }

    /**
     * Historical marker only. It does not change the saved answers, and Get Quote does not require it.
     *
     * @return array{marked: bool, message: string}
     */
    public function markSynthetic(Quotation $quotation, User $user): array
    {
        abort_unless($user->hasPermission('integrations.uat-rate'), 403);
        abort_unless($this->settings->uatDiagnosticRatingEnabled(), 403);
        $version = $quotation->latestVersion;
        abort_if($version === null, 404);
        $proposal = is_array($version->proposal_data) ? $version->proposal_data : [];
        $proposal['diagnostic_synthetic'] = true;
        $version->proposal_data = $proposal;
        $version->save();
        $this->activity->record($quotation, 'motor_quote.synthetic', 'This quotation was marked wholly synthetic for diagnostic UAT. The saved answers were not changed and no request was sent.', $quotation->customer_id, [
            'version_id' => $version->id,
            'called' => false,
        ]);

        return [
            'marked' => true,
            'message' => 'This quotation is marked wholly synthetic. The saved answers were not changed and no request was sent.',
        ];
    }

    /**
     * @return array{called: bool, message: string}
     */
    public function submit(Quotation $quotation, User $user, bool $withoutAbi = false): array
    {
        abort_unless($user->hasPermission('integrations.uat-rate'), 403);
        $quotation->loadMissing(['brand', 'latestVersion', 'product', 'customer']);
        $version = $quotation->latestVersion;
        abort_if($version === null, 404);

        $liveQuote = $this->settings->environment() === 'live' && $this->settings->addressesMatch();

        if ($liveQuote && $this->synthetic($quotation)) {
            return ['called' => false, 'message' => 'This quotation is marked synthetic. It was not sent to Live Open GI.'];
        }

        if (! $liveQuote && ! $this->settings->uatDiagnosticRatingEnabled()) {
            return ['called' => false, 'message' => 'Diagnostic UAT rating is not available in this environment. No request was sent.'];
        }

        $lock = Cache::lock('motor-diagnostic-quote-'.$version->id, 120);

        if (! $lock->get()) {
            return ['called' => false, 'message' => 'A rating request is already in progress for this version. No further request was sent.'];
        }

        try {
            $prepared = $this->prepare($quotation, $withoutAbi);

            if ($prepared === null) {
                $reason = $this->refusal($quotation, $withoutAbi);

                return ['called' => false, 'message' => $reason.' No request was sent.'];
            }

            if ($withoutAbi && str_contains($prepared['risk_xml'], '<ABICode')) {
                return ['called' => false, 'message' => 'The diagnostic test without an ABI code still contained a vehicle code. No request was sent.'];
            }

            $attempt = $this->openAttempt($quotation, $version, $user);

            try {
                $response = $this->client->getMotorQuote($quotation->brand, $prepared['request_xml'], $prepared['risk_xml']);
            } catch (HostedQuotesException $exception) {
                $this->recordPayload($attempt, $prepared['request_xml'], $prepared['risk_xml'], $this->exchange->responseXml);
                $attempt->status = 'failed';
                $attempt->http_status = app(HostedQuotesExchange::class)->httpStatus;
                $attempt->result = $exception->classification;
                $attempt->save();
                $this->storeFailure($version, $exception, $attempt, $prepared['risk_xml']);
                $this->activity->record($quotation, 'motor_quote.failed', $exception->getMessage(), $quotation->customer_id, [
                    'version_id' => $version->id,
                    'attempt_id' => $attempt->id,
                    'attempt_number' => $attempt->attempt_number,
                    'called' => true,
                    'classification' => $exception->classification,
                ]);

                return ['called' => true, 'message' => 'Rating attempt '.$attempt->attempt_number.' failed. '.$exception->getMessage()];
            }

            $attempt->status = 'completed';
            $attempt->http_status = $response['http_status'] ?? null;
            $attempt->result = is_string($response['parsed']['result'] ?? null) ? $response['parsed']['result'] : null;
            $this->recordPayload($attempt, $prepared['request_xml'], $prepared['risk_xml'], is_string($response['xml'] ?? null) ? $response['xml'] : $this->exchange->responseXml);
            $attempt->save();
            $this->store($version, $response['parsed'], $response['http_status'] ?? null, $attempt, $withoutAbi, $prepared['risk_xml']);
            $outcomes = is_array($response['parsed']['outcomes'] ?? null) ? $response['parsed']['outcomes'] : [];
            $count = count($outcomes);
            $quoted = collect($outcomes)->contains(fn (mixed $outcome): bool => is_array($outcome) && ($outcome['classification'] ?? null) === 'quoted');
            $message = $response['parsed']['result'] === 'provider_validation'
                ? 'Rating attempt '.$attempt->attempt_number.' was rejected by Open GI. '.$response['parsed']['provider_message'].($withoutAbi ? ' This is not a valid insurer quote.' : '')
                : ($count === 0
                    ? 'Rating attempt '.$attempt->attempt_number.' returned no insurer outcome. Nothing was invented.'
                    : ($quoted
                        ? ($withoutAbi
                            ? 'Rating attempt '.$attempt->attempt_number.' was stored without a vehicle ABI code. It is not a valid insurer quote and it is not for sale.'
                            : 'Rating attempt '.$attempt->attempt_number.' was stored. It is a diagnostic UAT result and it is not for sale.')
                        : 'Rating attempt '.$attempt->attempt_number.' returned insurer decisions and no premium. Referrals and refusals were stored. Nothing was priced.'));

            $this->activity->record($quotation, 'motor_quote.rated', $message, $quotation->customer_id, [
                'version_id' => $version->id,
                'attempt_id' => $attempt->id,
                'attempt_number' => $attempt->attempt_number,
                'called' => true,
                'result' => $response['parsed']['result'],
            ]);

            return ['called' => true, 'message' => $message];
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{sendable: bool, schema_valid: ?bool, blockers: list<string>, missing: list<string>, uncertainties: list<string>, request_xml: ?string, risk_xml: string}|null
     */
    private function prepare(Quotation $quotation, bool $allowMissingAbi = false): ?array
    {
        if (! $quotation->brand instanceof Brand) {
            return null;
        }

        $built = $this->built($quotation, $allowMissingAbi);

        if (! $built['sendable'] || ! is_string($built['request_xml'])) {
            return null;
        }

        try {
            $this->permit->grantDefaultPanel($this->settings);
        } catch (HostedQuotesException) {
            return null;
        }

        if (! $this->permit->allows($quotation->brand, 'Motor', $built['request_xml'], $built['risk_xml'])) {
            $this->permit->consume();

            return null;
        }

        return $built;
    }

    private function openAttempt(Quotation $quotation, QuoteVersion $version, User $user): MotorQuoteAttempt
    {
        return DB::transaction(function () use ($quotation, $version, $user): MotorQuoteAttempt {
            $latest = MotorQuoteAttempt::query()
                ->where('quote_version_id', $version->id)
                ->lockForUpdate()
                ->max('attempt_number');

            return MotorQuoteAttempt::query()->create([
                'quotation_id' => $quotation->id,
                'quote_version_id' => $version->id,
                'brand_id' => $quotation->brand_id,
                'requested_by' => $user->id,
                'attempt_number' => (int) $latest + 1,
                'status' => 'in_progress',
            ]);
        });
    }

    /**
     * @return array{sendable: bool, schema_valid: ?bool, blockers: list<string>, missing: list<string>, uncertainties: list<string>, request_xml: ?string, risk_xml: string}
     */
    private function built(Quotation $quotation, bool $allowMissingAbi = false): array
    {
        $prepared = $this->preparation->prepare($quotation, $allowMissingAbi);
        $risk = is_string($prepared['xml'] ?? null) ? $prepared['xml'] : '';
        $risk = preg_replace('/^\s*<\?xml[^>]*\?>\s*/', '', $risk) ?? $risk;
        $brand = $quotation->brand;
        $shared = $brand instanceof Brand && $this->settings->accountKey($brand) === 'riviera_group';
        $requestor = $shared ? $this->settings->requestorId($brand) : '';
        $broker = $shared ? $this->settings->brokerReference($brand) : '';
        $selectList = $shared ? $this->settings->privateCarSelectList() : '';
        $request = $requestor !== '' && $broker !== ''
            ? $this->requests->motorQuote($requestor, $broker, '99', $selectList !== '' ? $selectList : null)
            : null;
        $blockers = is_array($prepared['blockers'] ?? null) ? $prepared['blockers'] : [];
        $missing = is_array($prepared['missing'] ?? null) ? $prepared['missing'] : [];
        $uncertainties = is_array($prepared['uncertainties'] ?? null) ? $prepared['uncertainties'] : [];

        if (! $shared) {
            $blockers[] = 'This quotation is not on the shared broker account.';
        }

        if ($brand instanceof Brand) {
            array_push($blockers, ...$this->readiness->blockers($brand));
            array_push($uncertainties, ...$this->readiness->notes($brand));
        }

        if (! $this->settings->addressesMatch()) {
            $blockers[] = 'The WSDL and SOAP endpoint are not on the same Hosted eQuotes environment.';
        }

        if ($requestor === '' || $broker === '') {
            $blockers[] = 'The shared broker connection is not configured.';
        }

        if (is_string($request) && str_contains($request, '<Brand')) {
            $blockers[] = 'The diagnostic request included a brand element. It was not prepared.';
        }

        if ($selectList === '' && is_string($request) && str_contains($request, '<SelectList')) {
            $blockers[] = 'The diagnostic request included a panel number that is not configured.';
        }

        if ($selectList !== '' && is_string($request) && ! str_contains($request, '<SelectList>'.$selectList.'</SelectList>')) {
            $blockers[] = 'The diagnostic request did not use the configured panel number.';
        }

        if (($prepared['schema_valid'] ?? null) !== true) {
            $schemaErrors = array_values(array_filter(
                is_array($prepared['schema_errors'] ?? null) ? $prepared['schema_errors'] : [],
                fn (mixed $error): bool => is_string($error) && $error !== '',
            ));
            array_push($blockers, ...($schemaErrors === [] ? ['The Motor risk document has not passed the schema.'] : array_slice($schemaErrors, 0, 12)));
        }

        $proposal = $quotation->latestVersion?->proposal_data ?? [];
        $riskValues = is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [];

        foreach (app(OpenGiVehicleSelection::class)->confirmationConflicts(is_array($proposal) ? $proposal : [], $riskValues) as $conflict) {
            $blockers[] = $conflict.' The confirmed specification was not replaced.';
        }

        if ($allowMissingAbi && is_string($request) && str_contains($risk, '<ABICode')) {
            $blockers[] = 'The diagnostic test without an ABI code still contained a vehicle code.';
        }

        $sendable = $blockers === []
            && $missing === []
            && is_string($request)
            && str_starts_with(ltrim($risk), '<Risk')
            && ($prepared['schema_valid'] ?? null) === true;

        return [
            'sendable' => $sendable,
            'schema_valid' => $prepared['schema_valid'] ?? null,
            'blockers' => $blockers,
            'missing' => $missing,
            'uncertainties' => $uncertainties,
            'request_xml' => $request,
            'risk_xml' => $risk,
        ];
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function synthetic(Quotation $quotation): bool
    {
        $proposal = $quotation->latestVersion?->proposal_data;

        return is_array($proposal) && ($proposal['diagnostic_synthetic'] ?? false) === true;
    }

    /**
     * @param  list<string>  $blocked
     * @param  list<string>  $withoutAbi
     */
    private function onlyAbiBlocked(array $blocked, array $withoutAbi): bool
    {
        $extra = array_values(array_filter(
            $blocked,
            fn (string $blocker): bool => ! str_starts_with($blocker, 'No verified vehicle ABI code is stored.'),
        ));

        return $extra === $withoutAbi && $blocked !== $withoutAbi;
    }

    private function refusal(Quotation $quotation, bool $withoutAbi): string
    {
        $built = $this->built($quotation, $withoutAbi);
        $reason = $built['blockers'][0] ?? $built['missing'][0] ?? null;

        return is_string($reason) && $reason !== ''
            ? $reason
            : 'Get Quote needs a valid saved risk before it can be sent.';
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function store(QuoteVersion $version, array $parsed, ?string $httpStatus, MotorQuoteAttempt $attempt, bool $withoutAbi = false, ?string $riskXml = null): void
    {
        $reference = is_string($parsed['quote_reference'] ?? null) ? $parsed['quote_reference'] : null;
        $outcomes = is_array($parsed['outcomes'] ?? null) ? $parsed['outcomes'] : [];

        if (($parsed['result'] ?? null) === 'provider_validation' || $outcomes === []) {
            $record = $this->row(
                InsurerOutcome::ValidationError,
                'Open GI',
                $reference,
                null,
                is_string($parsed['provider_code'] ?? null) ? $parsed['provider_code'] : null,
                is_string($parsed['provider_message'] ?? null) ? $parsed['provider_message'] : 'Open GI did not return an insurer outcome.',
                null,
                null,
                null,
                null,
                null,
                $httpStatus,
                $attempt,
            );
            $record = $this->withoutAbi($record, $withoutAbi);
            $record = $this->withAttemptContext($record, $riskXml, true);
            $version->options()->create($record);
        }

        foreach ($outcomes as $outcome) {
            if (! is_array($outcome)) {
                continue;
            }

            $classification = (string) ($outcome['classification'] ?? '');
            $mapped = match ($classification) {
                'quoted' => InsurerOutcome::Quoted,
                'referral' => InsurerOutcome::Referred,
                'refusal' => InsurerOutcome::Declined,
                default => InsurerOutcome::Unavailable,
            };
            $premium = $mapped === InsurerOutcome::Quoted && is_numeric($outcome['display_premium'] ?? null)
                ? (string) $outcome['display_premium']
                : null;
            $reason = is_string($outcome['decision_reason'] ?? null) ? $outcome['decision_reason'] : null;

            if ($classification === 'manual_review') {
                $reason = 'The returned premium is a placeholder and is not offered as a quotation.';
            }

            $record = $this->row(
                $mapped,
                is_string($outcome['insurer'] ?? null) && $outcome['insurer'] !== '' ? $outcome['insurer'] : 'Not named',
                $reference,
                is_string($outcome['sequence'] ?? null) ? $outcome['sequence'] : null,
                is_string($outcome['decision'] ?? null) ? $outcome['decision'] : null,
                $reason,
                $premium,
                is_numeric($outcome['ipt'] ?? null) ? (string) $outcome['ipt'] : null,
                is_numeric($outcome['total_excess'] ?? null) ? (string) $outcome['total_excess'] : null,
                is_numeric($outcome['voluntary_excess'] ?? null) ? (string) $outcome['voluntary_excess'] : null,
                is_string($outcome['scheme_reference'] ?? null) ? $outcome['scheme_reference'] : null,
                $httpStatus,
                $attempt,
            );
            $record['response_data']['scheme_id'] = is_string($outcome['scheme_id'] ?? null) ? $outcome['scheme_id'] : null;
            $record['response_data']['pre_ipt_premium'] = is_numeric($outcome['pre_ipt_premium'] ?? null) ? (string) $outcome['pre_ipt_premium'] : null;
            $record['response_data']['provider_marker'] = is_string($outcome['provider_marker'] ?? null) ? $outcome['provider_marker'] : null;
            $record['response_data']['provider_fail'] = $this->providerField($outcome, 'eFail');
            $record['response_data']['workings'] = is_string($outcome['workings'] ?? null) ? $outcome['workings'] : null;
            $record = $this->withoutAbi($record, $withoutAbi);
            $record = $this->withAttemptContext($record, $riskXml, false);
            $version->options()->create($record);
        }
    }

    private function storeFailure(QuoteVersion $version, HostedQuotesException $exception, MotorQuoteAttempt $attempt, ?string $riskXml = null): void
    {
        $outcome = match ($exception->classification) {
            'timeout' => InsurerOutcome::Timeout,
            'provider', 'provider_error' => InsurerOutcome::ValidationError,
            default => InsurerOutcome::TechnicalError,
        };

        $record = $this->row(
            $outcome,
            'Open GI',
            null,
            null,
            $exception->providerCode,
            $exception->getMessage(),
            null,
            null,
            null,
            null,
            null,
            $attempt->http_status,
            $attempt,
        );
        $validation = in_array($exception->classification, ['provider', 'provider_error'], true);
        $version->options()->create($this->withAttemptContext($record, $riskXml, $validation));
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function withAttemptContext(array $record, ?string $riskXml, bool $validation): array
    {
        $endpoint = $this->settings->endpoint();
        $host = parse_url($endpoint, PHP_URL_HOST);
        $record['response_data']['endpoint'] = $endpoint;
        $record['response_data']['endpoint_host'] = is_string($host) ? $host : null;

        if ($validation && is_string($riskXml)) {
            $record['response_data']['submitted_postcodes'] = $this->postcodeElements($riskXml);
        }

        return $record;
    }

    /**
     * @return list<array{element: string, value: string}>
     */
    private function postcodeElements(string $riskXml): array
    {
        $found = [];

        if (preg_match_all('/<(PostCode|OvernightPostCode)>([^<]*)<\/\1>/', $riskXml, $matches, PREG_SET_ORDER) === false) {
            return [];
        }

        foreach ($matches as $match) {
            $found[] = [
                'element' => $match[1] === 'OvernightPostCode' ? 'Vehicle/OvernightPostCode' : 'Person/PostCode',
                'value' => $match[2],
            ];
        }

        return $found;
    }

    private function recordPayload(MotorQuoteAttempt $attempt, ?string $requestXml, ?string $riskXml, ?string $responseXml): void
    {
        $attempt->environment = $this->settings->environment();
        $attempt->endpoint = $this->settings->endpoint();
        $attempt->product = 'Motor';
        $attempt->select_list = $this->settings->privateCarSelectList();
        $attempt->request_xml = $requestXml;
        $attempt->risk_xml = $riskXml;
        $attempt->response_xml = $responseXml;
        $attempt->soap_request = $this->exchange->soapRequest;
        $attempt->soap_response = $this->exchange->soapResponse;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function withoutAbi(array $record, bool $withoutAbi): array
    {
        if ($withoutAbi) {
            $record['response_data']['omitted_abi'] = true;
            $record['response_data']['valid_quote'] = false;
        }

        return $record;
    }

    /**
     * @param  array<string, mixed>  $outcome
     */
    private function providerField(array $outcome, string $name): ?string
    {
        $fields = is_array($outcome['provider_fields'] ?? null) ? $outcome['provider_fields'] : [];

        foreach ($fields as $field) {
            if (is_array($field) && ($field['name'] ?? null) === $name && is_string($field['value'] ?? null) && $field['value'] !== '') {
                return $field['value'];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(
        InsurerOutcome $outcome,
        string $insurer,
        ?string $reference,
        ?string $sequence,
        ?string $reasonCode,
        ?string $reason,
        ?string $premium,
        ?string $ipt = null,
        ?string $excess = null,
        ?string $voluntaryExcess = null,
        ?string $scheme = null,
        ?string $httpStatus = null,
        ?MotorQuoteAttempt $attempt = null,
    ): array {
        $record = Insurer::query()->whereRaw('lower(name) = ?', [mb_strtolower($insurer)])->first();

        $live = $this->settings->environment() === 'live';

        return [
            'insurer_id' => $record?->id,
            'status' => QuoteStatus::Draft,
            'outcome' => $outcome,
            'provider' => 'hosted_quotes',
            'result_source' => $live ? 'production' : 'uat',
            'reason_code' => $reasonCode,
            'reason_text' => $reason,
            'gross_premium' => $premium,
            'ipt' => $ipt,
            'total' => $premium,
            'excess' => $excess,
            'voluntary_excess' => $voluntaryExcess,
            'currency' => 'GBP',
            'external_reference' => $reference,
            'quoted_at' => now(),
            'response_data' => [
                'diagnostic' => true,
                'label' => $live ? 'Open GI Live' : 'Open GI UAT — Diagnostic Rating',
                'customer_visible' => false,
                'panel' => $this->settings->privateCarSelectList() !== '' ? $this->settings->privateCarSelectList() : 'omitted',
                'http_status' => $httpStatus,
                'environment' => $this->settings->environment(),
                'attribution' => $live
                    ? 'Technical Live result on the shared Hosted eQuotes account. Not an All Sport sale.'
                    : 'Technical UAT on the shared Hosted eQuotes account. Not an All Sport quotation and not for sale.',
                'insurer_name' => $insurer,
                'scheme' => $scheme,
                'sequence' => $sequence,
                'quote_reference' => $reference,
                'attempt_id' => $attempt?->id,
                'attempt_number' => $attempt?->attempt_number,
            ],
        ];
    }
}
