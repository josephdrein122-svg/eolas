<?php

namespace App\Integrations\OpenGi;

use DOMDocument;
use DOMElement;

/**
 * A SOAP or HTTP success is not a broker transfer. Open GI must return a
 * success status and a broker reference. Queued, failed, and unreadable
 * responses do not confirm the transfer.
 */
class OpenGiInterchangeResponse
{
    public function __construct(
        public string $outcome,
        public ?string $reference,
        public string $message,
        public ?string $policyReference = null,
    ) {}

    public static function parse(string $xml): self
    {
        $unknown = 'Transfer outcome unknown — requires reconciliation';
        $dom = new DOMDocument;

        if (trim($xml) === '' || @$dom->loadXML($xml) !== true) {
            return new self('unknown', null, $unknown);
        }

        if ($dom->getElementsByTagName('Fault')->length > 0) {
            $detail = self::providerDetail([$dom]);

            return new self('failed', null, 'Open GI rejected the transfer.'.($detail !== '' ? ' '.$detail : ''));
        }

        $documents = [$dom];
        $returned = self::text($dom, ['return']);

        if (is_string($returned) && str_contains($returned, '<')) {
            $inner = new DOMDocument;

            if (@$inner->loadXML($returned) === true) {
                $documents[] = $inner;
            }
        }

        $status = self::text($dom, ['status', 'state', 'State', 'result', 'outcome']);
        $reference = self::reference($documents);

        if ($status === null) {
            foreach ($documents as $document) {
                $status = self::text($document, ['status', 'state', 'State', 'result', 'outcome']);

                if ($status !== null) {
                    break;
                }
            }
        }

        $normalised = strtoupper((string) $status);

        if (in_array($normalised, ['FAIL', 'FAILED', 'ERROR', 'REJECTED', 'N'], true)) {
            $detail = self::providerDetail($documents);
            $message = 'Open GI did not accept the transfer.';

            if ($detail !== '') {
                $message .= ' '.$detail;
            }

            return new self('failed', null, $message);
        }

        if (in_array($normalised, ['OK', 'S', 'SUCCESS', 'ACCEPTED', 'CONFIRMED'], true) && $reference !== null) {
            return new self('confirmed', $reference, 'Prospect created in Open GI', self::policyReference($documents));
        }

        return new self('unknown', null, $unknown);
    }

    /**
     * @param  list<DOMDocument>  $documents
     */
    private static function reference(array $documents): ?string
    {
        $found = [];

        foreach ($documents as $document) {
            foreach (['refno', 'APMPolicyReference', 'BrokerReference', 'brokerReference', 'policyRef'] as $name) {
                foreach ($document->getElementsByTagName($name) as $node) {
                    $value = trim((string) $node->textContent);

                    if ($value !== '') {
                        $found[$value] = $value;
                    }
                }
            }
        }

        return count($found) === 1 ? array_values($found)[0] : null;
    }

    /**
     * @param  list<DOMDocument>  $documents
     */
    private static function providerDetail(array $documents): string
    {
        $found = [];

        foreach ($documents as $document) {
            foreach (['error', 'faultstring'] as $name) {
                foreach ($document->getElementsByTagName($name) as $node) {
                    $value = self::safeDiagnostic($node->textContent);

                    if ($value !== '') {
                        $found[$value] = $value;
                    }
                }
            }
        }

        return implode(' ', $found);
    }

    /**
     * @param  list<DOMDocument>  $documents
     */
    private static function policyReference(array $documents): ?string
    {
        $found = [];

        foreach ($documents as $document) {
            foreach ($document->getElementsByTagName('polref') as $node) {
                $value = trim((string) $node->textContent);

                if ($value !== '') {
                    $found[$value] = $value;
                }
            }
        }

        return count($found) === 1 ? array_values($found)[0] : null;
    }

    /**
     * Provider messages from a create-apm reply. References are not invented.
     *
     * @return array{result: ?string, errors: list<string>, warnings: list<string>}
     */
    public static function diagnostics(string $xml): array
    {
        $parsed = self::parse($xml);
        $document = self::document($xml);
        $errors = [];
        $warnings = [];
        $result = null;

        if ($document instanceof DOMDocument) {
            foreach ($document->getElementsByTagName('result') as $node) {
                $value = self::safeDiagnostic($node->textContent);

                if ($value !== '' && $node->getElementsByTagName('*')->length === 0) {
                    $result = $value;
                }
            }

            foreach (['error', 'Fault'] as $name) {
                foreach ($document->getElementsByTagName($name) as $node) {
                    $value = self::safeDiagnostic($node->textContent);

                    if ($value !== '') {
                        $errors[] = $value;
                    }
                }
            }

            foreach ($document->getElementsByTagName('warning') as $node) {
                $value = self::safeDiagnostic($node->textContent);

                if ($value !== '') {
                    $warnings[] = $value;
                }
            }
        }

        if ($parsed->outcome === 'failed' && $parsed->message !== '' && $errors === []) {
            $errors[] = $parsed->message;
        }

        return [
            'result' => $result,
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * Field names named by an Open GI rejection, with the value from the request.
     *
     * @return list<array{path: string, frame: string, field: string, value: string, error: string}>
     */
    public static function fieldRejections(string $responseXml, string $requestXml): array
    {
        $rows = [];

        foreach (self::diagnostics($responseXml)['errors'] as $error) {
            $paths = [];

            if (preg_match_all('/\b((?:PC|CF|NEGX|EC|p\.cm|p\.py)\/[A-Za-z0-9.-]+)/', $error, $matches) > 0) {
                $paths = array_values(array_unique($matches[1]));
            }

            if ($paths === []) {
                $rows[] = [
                    'path' => '',
                    'frame' => '',
                    'field' => '',
                    'value' => '',
                    'error' => $error,
                ];

                continue;
            }

            foreach ($paths as $path) {
                [$frame, $field] = explode('/', $path, 2);
                $value = self::submittedValue($requestXml, $frame, $field);

                if ($value === '' && preg_match('/vt\s*:.*,\s*(\S+)\s*$/', $error, $valueMatch) === 1) {
                    $value = $valueMatch[1];
                }

                $rows[] = [
                    'path' => $path,
                    'frame' => $frame,
                    'field' => $field,
                    'value' => $value,
                    'error' => $error,
                ];
            }
        }

        return $rows;
    }

    /**
     * Leaf fields from the transmitted message, compared with the reply.
     * Values are not returned.
     *
     * @return list<array{section: string, tag: string, result: string}>
     */
    public static function fields(string $requestXml, ?string $responseXml): array
    {
        $request = self::document($requestXml);
        $response = is_string($responseXml) ? self::document($responseXml) : null;

        if (! $request instanceof DOMDocument) {
            return [];
        }

        $rows = [];

        foreach (['p.cm', 'p.py', 'PC', 'CF'] as $section) {
            $parent = $request->getElementsByTagName($section)->item(0);

            if (! $parent instanceof DOMElement) {
                continue;
            }

            foreach ($parent->childNodes as $child) {
                if (! $child instanceof DOMElement) {
                    continue;
                }

                $echoed = $response instanceof DOMDocument && self::echoed($response, $section, $child->localName);
                $rows[] = [
                    'section' => $section,
                    'tag' => $child->localName,
                    'result' => trim($child->textContent) === ''
                        ? 'Included empty'
                        : ($echoed ? 'Echoed by Open GI' : 'Included in XML, not echoed'),
                ];
            }
        }

        return $rows;
    }

    public static function financialNote(string $requestXml, string $responseXml): string
    {
        $notes = [];
        $premium = self::submittedValue($requestXml, 'NEGX', 'premium');

        foreach (['broker.adj', 'charge.amt', 'net.premium'] as $field) {
            $returned = self::submittedValue($responseXml, 'NEGX', $field);
            $submitted = self::submittedValue($requestXml, 'NEGX', $field);

            if ($returned === '' || self::sameAmount($returned, $submitted)) {
                continue;
            }

            $notes[] = $submitted === ''
                ? 'Open GI returned NEGX/'.$field.' as '.$returned.'. Eòlas did not submit that amount.'
                : 'Open GI returned NEGX/'.$field.' as '.$returned.'. Eòlas submitted '.$submitted.'.';
        }

        $returnedPremium = self::submittedValue($responseXml, 'NEGX', 'premium');

        if ($premium !== '' && $returnedPremium !== '' && $returnedPremium !== $premium) {
            $notes[] = 'Open GI returned premium '.$returnedPremium.'. The submitted insurer premium was '.$premium.'.';
        }

        $submittedReference = self::submittedValue($requestXml, 'NEGX', 'tran.ref');
        $returnedReference = self::submittedValue($responseXml, 'NEGX', 'tran.ref');

        if ($submittedReference !== '' && $returnedReference !== '' && $returnedReference !== $submittedReference) {
            $notes[] = 'Open GI stored transaction reference '.$returnedReference.'. The submitted reference was '.$submittedReference.'. The full NVT reference remains in Eòlas.';
        }

        return implode(' ', $notes);
    }

    private static function sameAmount(string $left, string $right): bool
    {
        if ($left === $right) {
            return true;
        }

        if ($left === '' || $right === '' || ! is_numeric($left) || ! is_numeric($right)) {
            return false;
        }

        return abs((float) $left - (float) $right) < 0.001;
    }

    private static function submittedValue(string $requestXml, string $frame, string $field): string
    {
        $document = self::document($requestXml);

        if (! $document instanceof DOMDocument) {
            return '';
        }

        foreach ($document->getElementsByTagName('*') as $parent) {
            if (! $parent instanceof DOMElement || strcasecmp($parent->localName, $frame) !== 0) {
                continue;
            }

            foreach ($parent->childNodes as $child) {
                if ($child instanceof DOMElement && strcasecmp($child->localName, $field) === 0) {
                    return trim($child->textContent);
                }
            }
        }

        return '';
    }

    private static function safeDiagnostic(string $value): string
    {
        $value = trim((string) preg_replace('/\s+/', ' ', $value));

        return trim((string) preg_replace('/(licenceKey|marsReference|bNumber)[^<\\s]*/i', '$1', $value));
    }

    private static function document(string $xml): ?DOMDocument
    {
        $dom = new DOMDocument;

        if (trim($xml) === '' || @$dom->loadXML($xml) !== true) {
            return null;
        }

        $returned = self::text($dom, ['return']);

        if (is_string($returned) && str_contains($returned, '<')) {
            $inner = new DOMDocument;

            if (@$inner->loadXML($returned) === true) {
                return $inner;
            }
        }

        return $dom;
    }

    private static function echoed(DOMDocument $document, string $section, string $tag): bool
    {
        foreach ($document->getElementsByTagName('*') as $parent) {
            if (! $parent instanceof DOMElement || strcasecmp($parent->localName, $section) !== 0) {
                continue;
            }

            foreach ($parent->childNodes as $child) {
                if (! $child instanceof DOMElement || strcasecmp($child->localName, $tag) !== 0) {
                    continue;
                }

                if ($child->getElementsByTagName('*')->length === 0 && trim($child->textContent) !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $names
     */
    private static function text(DOMDocument $dom, array $names): ?string
    {
        foreach ($names as $name) {
            $nodes = $dom->getElementsByTagName($name);

            if ($nodes->length !== 1) {
                continue;
            }

            $value = trim((string) $nodes->item(0)?->textContent);

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }
}
