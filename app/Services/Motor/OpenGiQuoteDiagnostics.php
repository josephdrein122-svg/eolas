<?php

namespace App\Services\Motor;

use App\Integrations\HostedQuotes\HostedQuotesException;
use App\Integrations\HostedQuotes\HostedQuotesQuoteResponse;
use App\Integrations\HostedQuotes\HostedQuotesRequestXml;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Integrations\HostedQuotes\OpenGiDiagnosticRedactor;
use App\Models\IntegrationAuditEvent;
use App\Models\MotorQuoteAttempt;
use App\Models\Quotation;
use DOMDocument;
use DOMElement;
use DOMText;

/**
 * Administrator view of a stored Open GI Motor rating attempt.
 * A missing payload is rebuilt from the saved version and labelled as a reconstruction.
 */
class OpenGiQuoteDiagnostics
{
    private const STANDALONE_RISK = <<<'XML'
<Risk>
  <Policy>
    <CoverDate>01/12/2026</CoverDate>
    <VolExcess>100</VolExcess>
    <InsRefused abiCode="N"/>
    <InsCancelled abiCode="N"/>
  </Policy>
  <Person>
    <FirstName>Test</FirstName>
    <Surname>Customer</Surname>
    <DateOfBirth>09/05/1989</DateOfBirth>
    <Address1>1 Test Street</Address1>
    <Address2>Test Town</Address2>
    <Address3>Devon</Address3>
    <PostCode>TQ4 6HA</PostCode>
    <PrivateMileage>10000</PrivateMileage>
    <BusinessMileage>0</BusinessMileage>
    <Commuting abiCode="N"/>
    <PersonalBus abiCode="N"/>
    <EmpBus abiCode="N"/>
    <AnothersBus abiCode="N"/>
    <CarriageOfGoods abiCode="N"/>
    <ExtendedUse abiCode="N"/>
    <LicType abiCode="F"/>
    <LicDate>01/01/2010</LicDate>
    <MaritalStatus abiCode="M"/>
    <HasAccidents abiCode="N"/>
    <HasConvictions abiCode="N"/>
    <Occupation>
      <EmpStat abiCode="E"/>
      <OccType abiCode="225"/>
    </Occupation>
  </Person>
  <Vehicle>
    <Registration>TESTREG</Registration>
    <Make>MC</Make>
    <ABICode>32133641</ABICode>
    <Doors>4</Doors>
    <Type>AMG LINE</Type>
    <PermittedDrivers abiCode="1"/>
    <YearManufacture>2020</YearManufacture>
    <EstimatedValue>20000</EstimatedValue>
    <EngineSize>1332</EngineSize>
    <NCBYears>7</NCBYears>
    <FuelType abiCode="002"/>
    <Owner abiCode="1"/>
    <Keeper abiCode="1"/>
    <NightLocation abiCode="1"/>
    <CoverType abiCode="01"/>
    <Modified abiCode="N"/>
  </Vehicle>
</Risk>
XML;

    public function __construct(
        private HostedQuotesQuoteResponse $responses,
        private HostedQuotesRequestXml $requests,
        private HostedQuotesSettings $settings,
        private MotorQuotePreparation $preparation,
        private OpenGiDiagnosticRedactor $redactor,
    ) {}

    /**
     * @return array{attempts: list<array<string, mixed>>}
     */
    public function present(Quotation $quotation): array
    {
        $quotation->loadMissing(['brand', 'customer', 'latestVersion', 'product']);
        $attempts = MotorQuoteAttempt::query()
            ->where('quotation_id', $quotation->id)
            ->with('quoteVersion')
            ->orderBy('attempt_number')
            ->get();

        return [
            'attempts' => $attempts->map(fn (MotorQuoteAttempt $attempt): array => $this->attempt($quotation, $attempt))->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function attempt(Quotation $quotation, MotorQuoteAttempt $attempt): array
    {
        $quotation->loadMissing(['brand', 'customer', 'latestVersion', 'product']);
        $attempt->loadMissing('quoteVersion');
        $risk = $this->risk($quotation, $attempt);
        $request = $this->request($quotation, $attempt);
        $response = $this->response($attempt);
        $parsed = $this->parsed(is_string($response['xml']) ? $response['xml'] : '');

        return [
            'id' => $attempt->id,
            'number' => $attempt->attempt_number,
            'at' => $attempt->created_at?->timezone(config('app.timezone'))->format('d/m/Y H:i:s'),
            'environment' => $attempt->environment ?: $this->settings->environment(),
            'endpoint' => $attempt->endpoint ?: $this->settings->endpoint(),
            'product' => $attempt->product ?: 'Motor',
            'select_list' => $attempt->select_list !== null && $attempt->select_list !== ''
                ? $attempt->select_list
                : ($this->selectList($request['xml']) ?: $this->settings->privateCarSelectList()),
            'risk_source' => $risk['source'],
            'risk_note' => $risk['note'],
            'risk_xml' => $this->pretty((string) $risk['xml']),
            'request_source' => $request['source'],
            'request_note' => $request['note'],
            'request_xml' => $this->pretty((string) $request['xml']),
            'soap_request' => $this->pretty((string) ($attempt->soap_request ?? '')),
            'soap_response' => $this->pretty((string) ($attempt->soap_response ?? '')),
            'response_source' => $response['source'],
            'response_note' => $response['note'],
            'response_xml' => $this->pretty((string) $response['xml']),
            'parsed' => $parsed,
            'comparison' => $this->compare((string) $risk['xml']),
        ];
    }

    public function report(Quotation $quotation, MotorQuoteAttempt $attempt, bool $redacted): string
    {
        abort_unless($attempt->quotation_id === $quotation->id, 404);
        $presented = $this->attempt($quotation, $attempt);
        $sections = [
            'Quotation '.$quotation->reference,
            'Rating attempt '.$presented['number'],
            'Recorded '.$presented['at'],
            'Environment '.$presented['environment'],
            'Endpoint '.$presented['endpoint'],
            'Product '.$presented['product'],
            'SelectList '.$presented['select_list'],
            '',
            'Risk source: '.$presented['risk_source'],
            $presented['risk_note'],
            $presented['risk_xml'],
            '',
            'Request source: '.$presented['request_source'],
            $presented['request_note'],
            $presented['request_xml'],
            '',
            'SOAP request',
            $presented['soap_request'] !== '' ? $presented['soap_request'] : 'The SOAP envelope was not stored for this attempt.',
            '',
            'Response source: '.$presented['response_source'],
            $presented['response_note'],
            $presented['response_xml'] !== '' ? $presented['response_xml'] : 'No provider response is stored for this attempt.',
            '',
            'SOAP response',
            $presented['soap_response'] !== '' ? $presented['soap_response'] : 'The SOAP response envelope was not stored for this attempt.',
        ];
        $report = implode("\n", $sections);

        return $redacted ? $this->redactor->export($report) : $this->redactor->secrets($report);
    }

    /**
     * @return array{source: string, note: string, xml: string}
     */
    private function risk(Quotation $quotation, MotorQuoteAttempt $attempt): array
    {
        if (is_string($attempt->risk_xml) && trim($attempt->risk_xml) !== '') {
            return [
                'source' => 'transmitted',
                'note' => 'This is the risk XML captured before transmission.',
                'xml' => $attempt->risk_xml,
            ];
        }

        return [
            'source' => 'reconstructed',
            'note' => $this->reconstructionNote($attempt),
            'xml' => $this->rebuildRisk($quotation, $attempt),
        ];
    }

    /**
     * @return array{source: string, note: string, xml: string}
     */
    private function request(Quotation $quotation, MotorQuoteAttempt $attempt): array
    {
        if (is_string($attempt->request_xml) && trim($attempt->request_xml) !== '') {
            return [
                'source' => 'transmitted',
                'note' => 'This is the getQuote request XML captured before transmission.',
                'xml' => $attempt->request_xml,
            ];
        }

        $brand = $quotation->brand;
        $requestor = $brand !== null ? $this->settings->requestorId($brand) : '';
        $broker = $brand !== null ? $this->settings->brokerReference($brand) : '';
        $selectList = $this->settings->privateCarSelectList();

        return [
            'source' => 'reconstructed',
            'note' => 'The original request XML was not stored. This document is rebuilt from the current broker settings.',
            'xml' => $requestor !== '' && $broker !== ''
                ? $this->requests->motorQuote($requestor, $broker, '99', $selectList !== '' ? $selectList : null)
                : '',
        ];
    }

    /**
     * @return array{source: string, note: string, xml: string}
     */
    private function response(MotorQuoteAttempt $attempt): array
    {
        if (is_string($attempt->response_xml) && trim($attempt->response_xml) !== '') {
            return [
                'source' => 'transmitted',
                'note' => 'This is the provider response captured for this attempt.',
                'xml' => $attempt->response_xml,
            ];
        }

        $audit = IntegrationAuditEvent::query()
            ->where('operation', 'getQuote')
            ->where('occurred_at', '>=', $attempt->created_at?->copy()->subSeconds(10))
            ->where('occurred_at', '<=', $attempt->created_at?->copy()->addMinutes(2))
            ->orderBy('occurred_at')
            ->get()
            ->first(function (IntegrationAuditEvent $event): bool {
                $xml = $event->response_meta['response_xml'] ?? null;

                return is_string($xml) && trim($xml) !== '';
            });
        $xml = is_array($audit?->response_meta) ? ($audit->response_meta['response_xml'] ?? null) : null;

        if (is_string($xml) && trim($xml) !== '') {
            return [
                'source' => 'audit',
                'note' => 'The response body was kept on the Open GI audit record for this attempt. The SOAP envelope was not stored.',
                'xml' => $xml,
            ];
        }

        return [
            'source' => 'absent',
            'note' => 'No provider response is stored for this attempt.',
            'xml' => '',
        ];
    }

    private function rebuildRisk(Quotation $quotation, MotorQuoteAttempt $attempt): string
    {
        $version = $attempt->quoteVersion;
        $current = $quotation->latestVersion;

        if ($version === null || $current === null || $version->id !== $current->id) {
            return '';
        }

        $prepared = $this->preparation->prepare($quotation);

        return is_string($prepared['xml'] ?? null) ? $prepared['xml'] : '';
    }

    private function reconstructionNote(MotorQuoteAttempt $attempt): string
    {
        $version = $attempt->quoteVersion;

        if ($version === null) {
            return 'The original risk XML was not stored, and the quotation version for this attempt is no longer available.';
        }

        if ($version->updated_at !== null && $attempt->created_at !== null && $version->updated_at->greaterThan($attempt->created_at)) {
            return 'The original risk XML was not stored. The quotation version changed after this attempt, so this reconstruction may differ from the document that was sent.';
        }

        return 'The original risk XML was not stored. This document was rebuilt from the quotation version saved before the attempt. That version was not changed afterwards.';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parsed(string $xml): array
    {
        if (trim($xml) === '') {
            return [];
        }

        try {
            $parsed = $this->responses->parse($xml);
        } catch (HostedQuotesException) {
            return [];
        }

        return array_map(function (mixed $outcome) use ($parsed): array {
            $outcome = is_array($outcome) ? $outcome : [];
            $fields = [];

            foreach ($outcome['provider_fields'] ?? [] as $field) {
                if (is_array($field) && is_string($field['name'] ?? null)) {
                    $fields[$field['name']] = $field['value'] ?? null;
                }
            }

            return [
                'insurer' => $outcome['insurer'] ?? null,
                'scheme' => $outcome['scheme_reference'] ?? null,
                'scheme_id' => $outcome['scheme_id'] ?? null,
                'premium' => $outcome['premium'] ?? null,
                'ipt' => $outcome['ipt'] ?? null,
                'total_excess' => $outcome['total_excess'] ?? null,
                'voluntary_excess' => $outcome['voluntary_excess'] ?? null,
                'decision' => $outcome['decision'] ?? null,
                'reason' => $outcome['decision_reason'] ?? null,
                'workings' => $outcome['workings'] ?? null,
                'marker' => $outcome['provider_marker'] ?? null,
                'fail' => $fields['eFail'] ?? null,
                'reference' => $parsed['quote_reference'] ?? null,
            ];
        }, is_array($parsed['outcomes'] ?? null) ? $parsed['outcomes'] : []);
    }

    /**
     * @return list<array{path: string, standalone: string, submitted: string, status: string}>
     */
    private function compare(string $submitted): array
    {
        $left = $this->fields(self::STANDALONE_RISK);
        $right = $this->fields($submitted);
        $paths = array_values(array_unique([...array_keys($left), ...array_keys($right)]));
        sort($paths);
        $rows = [];

        foreach ($paths as $path) {
            $standalone = $left[$path] ?? '';
            $value = $right[$path] ?? '';
            $rows[] = [
                'path' => $path,
                'standalone' => $standalone,
                'submitted' => $value,
                'status' => $standalone === '' ? 'additional' : ($value === '' ? 'missing' : ($standalone === $value ? 'same' : 'different')),
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    private function fields(string $xml): array
    {
        $xml = trim($xml);

        if ($xml === '') {
            return [];
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded !== true || ! $document->documentElement instanceof DOMElement) {
            return [];
        }

        $fields = [];
        $walk = function (DOMElement $node, string $path) use (&$walk, &$fields): void {
            $next = $path === '' ? $node->nodeName : $path.'/'.$node->nodeName;
            $text = '';

            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMText) {
                    $text .= $child->nodeValue;
                }
            }

            $text = trim($text);
            $attributes = [];

            if ($node->hasAttributes()) {
                foreach ($node->attributes as $attribute) {
                    $attributes[$attribute->nodeName] = $attribute->nodeValue;
                }
            }

            if ($node->parentNode instanceof DOMElement && ($text !== '' || $attributes !== [])) {
                $rendered = $text;

                if ($attributes !== []) {
                    $rendered = trim($rendered.' '.json_encode($attributes, JSON_UNESCAPED_SLASHES));
                }

                $fields[$next] = $rendered;
            }

            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $walk($child, $next);
                }
            }
        };
        $walk($document->documentElement, '');

        return $fields;
    }

    private function selectList(string $requestXml): string
    {
        if (preg_match('/<SelectList>([^<]*)<\/SelectList>/', $requestXml, $match) === 1) {
            return trim($match[1]);
        }

        return '';
    }

    private function pretty(string $xml): string
    {
        $xml = trim($xml);

        if ($xml === '') {
            return '';
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $document->preserveWhiteSpace = false;
        $document->formatOutput = true;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded !== true) {
            return $xml;
        }

        return trim($document->saveXML() ?: $xml);
    }
}
