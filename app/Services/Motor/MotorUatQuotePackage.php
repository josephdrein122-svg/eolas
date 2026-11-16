<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesRequestXml;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Models\Brand;

/**
 * Builds one Riviera UAT Motor getQuote package and does not send it.
 */
class MotorUatQuotePackage
{
    public function __construct(
        private MotorRatingReadiness $readiness,
        private HostedQuotesSettings $settings,
        private HostedQuotesRequestXml $requests,
    ) {}

    /**
     * @return array{
     *     submitted: bool,
     *     approved: bool,
     *     ready_for_submission: bool,
     *     quote_id: string,
     *     select_list: ?string,
     *     acceptance: string,
     *     vehicle_abi: string,
     *     request_xml: ?string,
     *     risk_xml: string,
     *     schema_valid: ?bool,
     *     blockers: list<string>,
     *     missing: list<string>,
     *     schema_errors: list<string>,
     *     submission_blockers: list<string>
     * }
     */
    public function prepare(Brand $brand): array
    {
        $risk = $this->readiness->answeredFictional($brand);
        $selectList = $brand->code === 'RIV' ? $this->settings->privateCarSelectList() : '';
        $requestorId = $this->settings->requestorId($brand);
        $brokerReference = $this->settings->brokerReference($brand);
        $request = null;

        if ($brand->code === 'RIV' && $requestorId !== '' && $brokerReference !== '') {
            $request = $this->requests->motorQuote($requestorId, $brokerReference, '99', $selectList !== '' ? $selectList : null);
        }

        $schemaValid = $risk['schema_valid'] === true;
        $clear = $risk['blockers'] === [] && $risk['missing'] === [];
        $submissionBlockers = [];

        if ($brand->code !== 'RIV') {
            $submissionBlockers[] = 'The package is limited to Riviera.';
        }

        if ($requestorId === '' || $brokerReference === '') {
            $submissionBlockers[] = 'The Riviera UAT RequestorID and BrokerReference must both be configured.';
        }

        if ($selectList === '') {
            $submissionBlockers[] = 'The Private Car SelectList number is not configured.';
        }

        if (! $schemaValid) {
            $submissionBlockers[] = 'The risk XML has not passed the Motor schema.';
        }

        if (! $clear) {
            $submissionBlockers[] = 'The fictional risk still has an unanswered or unmapped answer.';
        }

        $submissionBlockers[] = 'Explicit approval for the one UAT getQuote has not been given.';

        return [
            'submitted' => false,
            'approved' => false,
            'ready_for_submission' => false,
            'quote_id' => '99',
            'select_list' => $selectList !== '' ? $selectList : null,
            'acceptance' => $schemaValid
                ? 'Schema-valid — insurer acceptance unverified.'
                : 'Not schema-valid',
            'vehicle_abi' => str_contains($risk['xml'], '<ABICode') ? 'present' : 'unknown',
            'request_xml' => $request,
            'risk_xml' => $risk['xml'],
            'schema_valid' => $risk['schema_valid'],
            'blockers' => $risk['blockers'],
            'missing' => $risk['missing'],
            'schema_errors' => $risk['schema_errors'],
            'submission_blockers' => $submissionBlockers,
        ];
    }

    /**
     * One All Sport or Riviera diagnostic package that omits SelectList.
     * It does not call Open GI and it does not replace the panel safety check.
     *
     * @return array<string, mixed>
     */
    public function prepareDefaultPanel(Brand $brand): array
    {
        $risk = $this->readiness->answeredFictional($brand);
        $shared = $this->settings->accountKey($brand) === 'riviera_group';
        $requestorId = $shared ? $this->settings->requestorId($brand) : '';
        $brokerReference = $shared ? $this->settings->brokerReference($brand) : '';
        $request = null;

        if ($shared && $requestorId !== '' && $brokerReference !== '') {
            $request = $this->requests->motorQuote($requestorId, $brokerReference, '99', null);
        }

        $submissionBlockers = [];

        if (! $shared) {
            $submissionBlockers[] = 'The default-panel test is limited to the shared Riviera group account.';
        }

        if ($requestorId === '' || $brokerReference === '') {
            $submissionBlockers[] = 'The shared UAT RequestorID and BrokerReference must both be configured.';
        }

        if ($request !== null && str_contains($request, '<SelectList')) {
            $submissionBlockers[] = 'SelectList was present. The default-panel test omits it.';
        }

        if ($request !== null && str_contains($request, '<Brand')) {
            $submissionBlockers[] = 'An unverified Brand element was present.';
        }

        if ($risk['schema_valid'] !== true) {
            $submissionBlockers[] = 'The risk XML has not passed the Motor schema.';
        }

        if ($risk['blockers'] !== [] || $risk['missing'] !== []) {
            $submissionBlockers[] = 'The fictional risk still has an unanswered or unmapped answer.';
        }

        $submissionBlockers[] = 'This is a technical UAT on the shared Hosted eQuotes account. Open GI has not attributed it to All Sport.';
        $submissionBlockers[] = 'It is not a customer quotation, it is not offered for sale, and it is not sent to the back office.';
        $submissionBlockers[] = 'A response from the first configured list may be a taxi panel. That is a diagnostic, not a Private Car quotation, unless the insurer and product are verified.';
        $submissionBlockers[] = 'Explicit approval for the one UAT getQuote has not been given.';

        return [
            'submitted' => false,
            'approved' => false,
            'ready_for_submission' => false,
            'production' => false,
            'one_use' => true,
            'select_list' => null,
            'attribution' => 'Technical UAT on the shared Hosted eQuotes account. Open GI attribution to All Sport is not claimed.',
            'quote_id' => '99',
            'acceptance' => $risk['schema_valid'] === true
                ? 'Schema-valid — insurer acceptance unverified.'
                : 'Not schema-valid',
            'vehicle_abi' => str_contains($risk['xml'], '<ABICode') ? 'present' : 'unknown',
            'request_xml' => $request,
            'risk_xml' => $risk['xml'],
            'schema_valid' => $risk['schema_valid'],
            'blockers' => $risk['blockers'],
            'missing' => $risk['missing'],
            'schema_errors' => $risk['schema_errors'],
            'submission_blockers' => $submissionBlockers,
        ];
    }
}
