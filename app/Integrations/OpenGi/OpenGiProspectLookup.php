<?php

namespace App\Integrations\OpenGi;

use Carbon\Carbon;
use DOMDocument;
use DOMElement;
use Throwable;

/**
 * Reads one existing Open GI prospect with the verified export-apm request.
 * Searching does not create or update a customer, quotation, or policy.
 */
class OpenGiProspectLookup
{
    public function __construct(private OpenGiExportCaller $caller) {}

    /**
     * @return array{broker: string, policy: string}|null
     */
    public function references(string $query): ?array
    {
        $value = strtoupper(preg_replace('/\s+/', '', trim($query)) ?? '');

        if (preg_match('/^([A-Z]{2,6}\d{2,6})PC\d+$/', $value, $matches) === 1) {
            return ['broker' => $matches[1], 'policy' => $value];
        }

        if (preg_match('/^[A-Z]{2,6}\d{2,6}$/', $value) === 1) {
            return ['broker' => $value, 'policy' => $value.'PC1'];
        }

        return null;
    }

    public function xml(string $brokerRef, string $policyRef, ?string $branch = null): string
    {
        $branch ??= $this->branch();
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;

        $root = $document->createElement('xmlexecute');
        $document->appendChild($root);

        $job = $document->createElement('job');
        $root->appendChild($job);
        $job->appendChild($document->createElement('queue', '1'));
        $job->appendChild($document->createElement('branch', $branch));

        $parameters = $document->createElement('parameters');
        $root->appendChild($parameters);
        $yzt = $document->createElement('yzt');
        $parameters->appendChild($yzt);
        $yzt->appendChild($document->createElement('Char20.1', 'export-apm'));

        $apmData = $document->createElement('apmdata');
        $root->appendChild($apmData);

        $prospect = $document->createElement('prospect');
        $apmData->appendChild($prospect);
        $customer = $document->createElement('p.cm');
        $prospect->appendChild($customer);
        $reference = $document->createElement('refno');
        $reference->appendChild($document->createTextNode($brokerRef));
        $customer->appendChild($reference);

        $policy = $document->createElement('apmpolicy');
        $apmData->appendChild($policy);
        $policyRow = $document->createElement('p.py');
        $policy->appendChild($policyRow);
        $policyReference = $document->createElement('polref');
        $policyReference->appendChild($document->createTextNode($policyRef));
        $policyRow->appendChild($policyReference);

        return (string) $document->saveXML();
    }

    /**
     * @return array<string, mixed>
     */
    public function lookup(string $brokerRef, string $policyRef, bool $includeRaw = false): array
    {
        $brokerRef = strtoupper(trim($brokerRef));
        $policyRef = strtoupper(trim($policyRef));
        $branch = $this->branch();
        $references = $this->references($brokerRef);

        if ($references === null || $references['broker'] !== $brokerRef || preg_match('/^[A-Z]{2,6}\d{2,6}PC\d+$/', $policyRef) !== 1) {
            return $this->failure('Open GI lookup accepts an exact prospect reference only.', $brokerRef, $branch);
        }

        $xml = $this->xml($brokerRef, $policyRef, $branch);

        try {
            $raw = $this->caller->processMessage($xml, $branch);
        } catch (Throwable $exception) {
            report($exception);

            return $this->failure('Open GI could not be reached. The customer list is unchanged.', $brokerRef, $branch);
        }

        $parsed = $this->parse($raw, $brokerRef, $policyRef);
        $parsed['branch'] = $branch;

        if ($includeRaw) {
            $parsed['raw'] = $raw;
        }

        return $parsed;
    }

    public function branch(): string
    {
        return '0';
    }

    /**
     * @return array<string, mixed>
     */
    private function failure(string $message, string $reference, string $branch): array
    {
        return [
            'ok' => false,
            'message' => $message,
            'reference' => $reference,
            'branch' => $branch,
            'import_enabled' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parse(string $payload, string $brokerRef, string $policyRef): array
    {
        $document = $this->document($payload);

        if (! $document instanceof DOMDocument) {
            return $this->failure('Open GI returned a response that could not be read.', $brokerRef, $this->branch());
        }

        $result = '';

        foreach ($document->getElementsByTagName('result') as $node) {
            if ($node->parentNode instanceof DOMElement && $node->parentNode->localName === 'messages') {
                $result = strtoupper(trim($node->textContent));
                break;
            }
        }

        $customer = $this->values($this->element($document, ['apmdata', 'prospect', 'p.cm']));
        $policy = $this->values($this->element($document, ['apmdata', 'apmpolicy', 'p.py']));
        $risk = $this->values($this->element($document, ['apmdata', 'apmpolicy', 'pc']));
        $vehicle = $this->values($this->element($document, ['apmdata', 'apmpolicy', 'cf']));
        $returnedReference = strtoupper($customer['refno'] ?? '');
        $returnedProspect = strtoupper($policy['prospect.ref'] ?? '');
        $returnedPolicy = strtoupper($policy['polref'] ?? '');

        if ($result !== 'OK' || $returnedReference !== $brokerRef || ($returnedProspect !== '' && $returnedProspect !== $brokerRef) || ($returnedPolicy !== '' && $returnedPolicy !== $policyRef)) {
            return $this->failure('No Open GI prospect was found for '.$brokerRef.'.', $brokerRef, $this->branch());
        }

        $name = $customer['name'] ?? ($risk['name'] ?? '');
        $forenames = $customer['forenames'] ?? '';
        $surname = $customer['surname'] ?? '';

        if ($surname === '' && $forenames !== '' && str_starts_with($name, $forenames.' ')) {
            $surname = trim(substr($name, strlen($forenames) + 1));
        }

        $productCode = strtoupper($policy['ptype'] ?? '');
        $registration = $vehicle['reg'] ?? '';
        $phone = $this->contact($customer, ['tel', 'telephone', 'phone', 'tel1', 'tel.home']);
        $mobile = $this->contact($customer, ['mobile', 'mob', 'mobile1']);
        $dateOfBirth = $this->isoDate($customer['dob'] ?? ($risk['birthdate'] ?? ''));
        $profile = [
            'title' => $customer['title'] ?? '',
            'first_name' => $forenames,
            'last_name' => $surname,
            'email' => $customer['email'] ?? '',
            'phone' => $phone,
            'mobile' => $mobile,
            'date_of_birth' => $dateOfBirth,
            'line_1' => $customer['addr1'] ?? '',
            'line_2' => $customer['addr2'] ?? '',
            'city' => $customer['addr3'] ?? '',
            'county' => $customer['addr4'] ?? '',
            'postcode' => $customer['pcode'] ?? '',
            'registration' => $registration,
            'inception_date' => $this->isoDate($vehicle['cover.date'] ?? ''),
            'ncb_years' => is_numeric($risk['own.ncb'] ?? null) ? (string) (int) $risk['own.ncb'] : '',
            'private_mileage' => is_numeric($risk['private.mileage'] ?? null) ? (string) (int) $risk['private.mileage'] : '',
        ];
        $displayed = [
            'Title' => $profile['title'],
            'Full name' => $name,
            'Forenames' => $forenames,
            'Surname' => $surname,
            'Date of birth' => $customer['dob'] ?? ($risk['birthdate'] ?? ''),
            'Address' => implode(', ', array_filter([
                $profile['line_1'],
                $profile['line_2'],
                $profile['city'],
                $profile['county'],
            ])),
            'Postcode' => $profile['postcode'],
            'Email' => $profile['email'],
            'Telephone' => $phone,
            'Mobile' => $mobile,
        ];

        return [
            'ok' => true,
            'message' => null,
            'reference' => $returnedReference,
            'policy_reference' => $returnedPolicy,
            'name' => $name,
            'product_code' => $productCode,
            'product' => $productCode === 'PC' ? 'Private Car' : $productCode,
            'registration' => $registration,
            'summary' => trim(($productCode === 'PC' ? 'Private Car' : $productCode).($registration !== '' ? ' · '.$registration : '')),
            'profile' => $profile,
            'customer' => $displayed,
            'policy' => [
                'Prospect policy reference' => $returnedPolicy,
                'Product type' => $productCode === 'PC' ? 'Private Car' : $productCode,
                'Created date' => $policy['created'] ?? '',
                'Insurer' => $policy['insurer'] ?? '',
                'Current status' => $policy['status'] ?? '',
            ],
            'vehicle' => [
                'Registration' => $registration,
                'Cover start date' => $vehicle['cover.date'] ?? '',
                'Rated postcode' => $vehicle['rated.pcode'] ?? '',
                'Private mileage' => $this->mileage($risk['private.mileage'] ?? ''),
                'Business mileage' => $this->mileage($risk['business.mileage'] ?? ''),
                'NCB type' => $risk['ncb.type'] ?? '',
                'NCB years' => $this->years($risk['own.ncb'] ?? ''),
                'Owner' => $risk['owner'] ?? '',
                'Keeper' => $risk['keeper'] ?? '',
                'Main driver' => $risk['main.driver'] ?? '',
            ],
        ];
    }

    private function document(string $payload): ?DOMDocument
    {
        $document = $this->load($payload);

        if (! $document instanceof DOMDocument) {
            return null;
        }

        $returned = '';

        foreach ($document->getElementsByTagName('return') as $node) {
            $returned = trim($node->textContent);
            break;
        }

        if ($returned !== '' && str_contains($returned, '<')) {
            return $this->load($returned);
        }

        return $document;
    }

    private function load(string $xml): ?DOMDocument
    {
        $document = new DOMDocument;
        $document->resolveExternals = false;
        $document->substituteEntities = false;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded === true ? $document : null;
    }

    /**
     * @param  list<string>  $path
     */
    private function element(DOMDocument $document, array $path): ?DOMElement
    {
        $nodes = [$document->documentElement];

        foreach ($path as $name) {
            $next = [];

            foreach ($nodes as $node) {
                if (! $node instanceof DOMElement) {
                    continue;
                }

                foreach ($node->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->localName === $name) {
                        $next[] = $child;
                    }
                }
            }

            if ($next === []) {
                return null;
            }

            $nodes = $next;
        }

        $found = $nodes[0] ?? null;

        return $found instanceof DOMElement ? $found : null;
    }

    /**
     * @return array<string, string>
     */
    private function values(?DOMElement $parent): array
    {
        if (! $parent instanceof DOMElement) {
            return [];
        }

        $values = [];

        foreach ($parent->childNodes as $child) {
            if (! $child instanceof DOMElement || isset($values[$child->localName])) {
                continue;
            }

            if (in_array(strtolower($child->localName), ['key', 'broker.ref', 'usageremaining'], true)) {
                continue;
            }

            foreach ($child->childNodes as $nested) {
                if ($nested instanceof DOMElement) {
                    continue 2;
                }
            }

            $text = trim($child->textContent);

            if ($text !== '') {
                $values[$child->localName] = $text;
            }
        }

        return $values;
    }

    /**
     * @param  array<string, string>  $values
     * @param  list<string>  $keys
     */
    private function contact(array $values, array $keys): string
    {
        foreach ($keys as $key) {
            $value = trim($values[$key] ?? '');

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function isoDate(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        foreach (['d/m/Y', 'Y-m-d', 'd-m-Y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);
            } catch (Throwable) {
                continue;
            }

            if ($date instanceof Carbon && $date->format($format) === $value) {
                return $date->toDateString();
            }
        }

        return '';
    }

    private function mileage(string $value): string
    {
        if ($value === '' || ! is_numeric($value)) {
            return $value;
        }

        return number_format((float) $value);
    }

    private function years(string $value): string
    {
        if ($value === '' || ! is_numeric($value)) {
            return $value;
        }

        $years = (int) $value;

        return $years.' '.($years === 1 ? 'year' : 'years');
    }
}
