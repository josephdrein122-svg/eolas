<?php

namespace App\Integrations\OpenGi;

use App\Models\HostedQuoteList;
use App\Models\HostedQuoteValue;
use App\Models\InsurerQuoteSelection;
use App\Models\Quotation;
use App\Models\Scopes\BrandScope;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;

/**
 * Builds a create-apm message from the saved quotation.
 *
 * Hosted Quotes sendToBroker is a different operation. It imports a getQuote
 * result with a quote reference and insurer sequence. This message creates
 * the pre-payment broker prospect and does not call getQuote.
 *
 * Only fields from the previous create-apm message are written. Sporting
 * profession, claims, convictions, and additional drivers stay off the XML
 * until Open GI confirms a destination field. TX is the taxi product code
 * and is never written for Private Car.
 */
class OpenGiInterchangeMessage
{
    /** @var array<string, \Illuminate\Support\Collection<int, mixed>> */
    private array $listIds = [];

    /** @var array<string, string> */
    private array $listedCodes = [];

    public function __construct(private OpenGiEnumerationMapper $enumerations) {}
    /**
     * @return array{
     *     kind: string,
     *     branch: string,
     *     queue: string,
     *     customer: string,
     *     product: string,
     *     insurer: ?string,
     *     missing: list<string>,
     *     unmapped: list<string>,
     *     notes: list<string>,
     *     xml: string,
     *     envelope: string,
     *     credentials: array{licence_key: bool, mars_reference: bool, b_number: bool, wsdl: bool}
     * }
     */
    public function build(Quotation $quotation, string $kind): array
    {
        $this->listIds = [];
        $this->listedCodes = [];
        $quotation->loadMissing(['customer', 'latestVersion', 'product']);
        $values = $this->values($quotation);
        $customer = $quotation->customer;
        $forename = trim((string) ($customer?->first_name ?? ''));
        $surname = trim((string) ($customer?->last_name ?? ''));
        $name = trim($forename.' '.$surname);
        $selection = $kind === 'selected_insurer' ? $this->selection($quotation) : null;
        $insurer = $selection?->insurer_name;
        $policyType = $this->policyType($quotation);
        $destination = $this->destination($quotation);
        $address = [
            'line1' => $this->text($values, 'address_line_1'),
            'line2' => $this->text($values, 'address_line_2'),
            'town' => $this->text($values, 'city'),
            'postcode' => $this->text($values, 'postcode'),
        ];
        $telephone = trim((string) ($customer?->phone ?: $customer?->mobile));
        $email = trim((string) ($customer?->email ?? ''));

        if ($telephone === '') {
            $telephone = $this->text($values, 'phone');
        }

        if ($email === '') {
            $email = $this->text($values, 'email');
        }
        $dob = $this->date($this->text($values, 'date_of_birth') ?: $customer?->date_of_birth?->toDateString());
        $coverDate = $this->date($this->text($values, 'inception_date') ?: $quotation->inception_date?->toDateString());
        $registration = $this->text($values, 'registration');
        $missing = [];

        foreach ([
            'Forename' => $forename,
            'Surname' => $surname,
            'Date of birth' => $dob,
            'Address line 1' => $address['line1'],
            'Postcode' => $address['postcode'],
            'Registration' => $registration,
            'Cover start date' => $coverDate,
        ] as $label => $value) {
            if ($value === '') {
                $missing[] = $label;
            }
        }

        if ($telephone === '' && $email === '') {
            $missing[] = 'Telephone or email';
        }

        if ($kind === 'selected_insurer' && $insurer === null) {
            $missing[] = 'Selected insurer';
        }

        if ($policyType === null) {
            $missing[] = 'Private Car policy type is not confirmed';
        }

        if (! $destination['authorised']) {
            $missing[] = 'Open GI branch is not authorised for this product';
        }

        $notes = [
            'OpenInterchange processMessage with create-apm prepares the broker prospect before payment. It does not take payment, bind cover, or issue a policy.',
            'Hosted Quotes sendToBroker is a different operation. It needs the getQuote reference and insurer sequence, and it is not used here.',
            'The XML is nested inside xmlSubmission. It is not wrapped in CDATA.',
            'Branch '.($destination['branch'] !== '' ? $destination['branch'] : 'not authorised').' and queue '.$this->config('queue', '1').' come from the product route. No request is sent unless transmission is switched on.',
            'P.PY/INSURER is not written. Open GI rejected insurer names and NVT scheme codes for that element.',
            'NEGX and EC are prepared for the comprehensive transfer and are not in the verified transfer. TEMP and GD appear in Hosted eQuotes or create-brooms samples. They have no confirmed create-apm destination, so they are not sent.',
        ];

        if ($kind === 'no_insurer') {
            $notes[] = 'No insurer is selected, so INSURER is omitted. An insurer has not been invented.';
        }

        if ($policyType === null) {
            $notes[] = 'Private Car has no confirmed Open GI policy type. TX is the taxi product code and is not written.';
        }

        $privateMileage = $this->text($values, 'private_mileage');
        $businessMileage = $this->text($values, 'business_mileage');
        $annualMileage = $this->text($values, 'annual_mileage');

        if ($privateMileage === '' && $annualMileage !== '' && $businessMileage === '' && ! $this->businessUse($values)) {
            $privateMileage = $annualMileage;
            $notes[] = 'Private mileage uses the saved annual mileage. No business mileage is recorded.';
        }

        $overnight = $this->text($values, 'overnight_postcode');
        $ratedPostcode = $overnight !== '' ? $overnight : $address['postcode'];

        if ($overnight === '' && $address['postcode'] !== '') {
            $notes[] = 'The rated postcode is the saved proposer postcode. No separate overnight postcode is recorded.';
        }

        $kept = [];

        foreach ([
            'Make' => $this->text($values, 'make'),
            'Model' => $this->text($values, 'model'),
            'Vehicle ABI' => $this->abi($quotation),
            'Vehicle use' => $this->text($values, 'usage'),
            'Annual mileage' => $annualMileage,
            'Occupation' => $this->text($values, 'occupation'),
            'Sporting profession' => $this->text($values, 'sporting_profession'),
            'Claims' => $this->text($values, 'claims'),
            'Convictions' => $this->text($values, 'convictions'),
        ] as $label => $value) {
            if ($value !== '') {
                $kept[] = $label;
            }
        }

        if ($kept !== []) {
            $notes[] = implode(', ', $kept).' remain on the quotation. They are not in the verified transfer. A prepared UAT mapping is used only when its element and enumeration are confirmed.';
        }

        $drivers = $quotation->latestVersion?->proposal_data['motor_risk']['additional_drivers'] ?? [];

        if (is_array($drivers) && $drivers !== []) {
            $notes[] = 'Additional drivers remain on the quotation. The confirmed message has one proposer, so they are not written into the XML.';
        }

        $quoteReference = is_array($selection?->snapshot) ? ($selection->snapshot['quote_reference'] ?? null) : null;

        if (is_string($quoteReference) && $quoteReference !== '') {
            $notes[] = 'The Hosted Quotes reference stays on the quotation and is not replaced by a broker reference.';
        }

        if ($telephone === '') {
            $notes[] = 'No telephone is saved, so TEL is not written.';
        }

        if ($this->text($values, 'licence_type') !== '' || $this->text($values, 'licence_date') !== '' || $this->text($values, 'licence_held') !== '' || $this->text($values, 'licence_number') !== '') {
            $kept[] = 'Driving licence';
            $notes[] = 'Driving licence type is awaiting an Open GI enumeration. The licence date is prepared for UAT as PC/dateobt. Neither is in the verified transfer. A licence number is not sent because the element name is not confirmed.';
        }

        if ($quotation->product?->code === 'taxi') {
            $notes[] = 'Taxi uses policy type TX on OpenInterchange create-apm. An NVT or aggregator reference is not a Hosted eQuotes getQuote reference, so sendToBroker is not used.';
            $notes[] = ($destination['brand'] !== '' ? $destination['brand'] : 'The brand').' is shown before transmission and is not written into P.PY. create-apm has no confirmed Brand element.';
        }

        $gender = $this->coded($quotation, 'UQR25', $this->text($values, 'gender'), null, 'Gender', $notes, $missing);
        $prospect = array_filter([
            'refno' => '',
            'NAME' => $name,
            'ADDR1' => $address['line1'],
            'ADDR2' => $address['line2'],
            'ADDR3' => $address['town'],
            'PCODE' => $address['postcode'],
            'TEL' => $telephone,
            'FORENAMES' => $forename,
            'TITLE' => $this->coded($quotation, 'uQRTL', $this->text($values, 'title'), null, 'Title', $notes, $missing),
            'EMAIL' => $email,
            'DOB' => $dob,
            'MAR' => $this->coded($quotation, 'UQR17', $this->text($values, 'marital_status'), 'MaritalStatus', 'Marital status', $notes, $missing),
            'SEX' => $gender,
            'EXEC' => $this->config('exec'),
        ], fn (string $value, string $key): bool => $key === 'refno' || $value !== '', ARRAY_FILTER_USE_BOTH);
        $policy = array_filter([
            'Ptype' => $policyType ?? '',
            'EXEC' => $this->config('exec'),
        ], fn (string $value): bool => $value !== '');
        $driver = array_filter([
            'sex' => $gender,
            'name' => $name,
            'birthdate' => $dob,
            'private.mileage' => $privateMileage,
            'business.mileage' => $businessMileage,
            'ncb.type' => $this->coded($quotation, 'UQR44', $this->text($values, 'ncb_type') ?: $this->text($values, 'ncb_earned_on'), 'NCBType', 'No-claims type', $notes, $missing),
            'forenames' => $forename,
            'surname' => $surname,
            'llauthority' => $this->coded($quotation, 'QRCA', $this->text($values, 'licensing_authority'), 'TaxiLicenceAuth', 'Licensing authority', $notes, $missing),
            'own.ncb' => $this->text($values, 'ncb_years'),
        ], fn (string $value): bool => $value !== '');
        $cover = array_filter([
            'rated.postcode' => $ratedPostcode,
            'protected.bonus' => $this->coded($quotation, 'UQR19', $this->text($values, 'ncb_protected'), null, 'No-claims protection', $notes, $missing),
            'cover.date' => $coverDate,
            'reg' => $registration,
            'owner' => $this->coded($quotation, 'UQR08', $this->text($values, 'owner'), 'Keeper', 'Registered owner', $notes, $missing),
            'keeper' => $this->coded($quotation, 'UQR08', $this->text($values, 'keeper'), 'Keeper', 'Registered keeper', $notes, $missing),
        ], fn (string $value): bool => $value !== '');

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $execute = $dom->createElement('xmlexecute');
        $dom->appendChild($execute);
        $job = $dom->createElement('job');
        $execute->appendChild($job);
        $this->textNode($dom, $job, 'queue', $this->config('queue', '1'));
        $this->textNode($dom, $job, 'branch', $destination['branch']);
        $parameters = $dom->createElement('parameters');
        $execute->appendChild($parameters);
        $yzt = $dom->createElement('yzt');
        $parameters->appendChild($yzt);
        $this->textNode($dom, $yzt, 'Char20.1', 'create-apm');
        $data = $dom->createElement('apmdata');
        $execute->appendChild($data);
        $prospectNode = $dom->createElement('prospect');
        $data->appendChild($prospectNode);
        $this->group($dom, $prospectNode, 'p.cm', $prospect);
        $policyNode = $dom->createElement('apmpolicy');
        $data->appendChild($policyNode);
        $this->group($dom, $policyNode, 'p.py', $policy);
        $this->group($dom, $policyNode, 'PC', $driver);
        $this->group($dom, $policyNode, 'CF', $cover);
        $xml = $dom->saveXML($execute) ?: '';

        return [
            'kind' => $kind,
            'branch' => $destination['branch'],
            'branch_authorised' => $destination['authorised'],
            'brand' => $destination['brand'],
            'insurer_transferred' => false,
            'queue' => $this->config('queue', '1'),
            'customer' => $name !== '' ? $name : 'Not recorded',
            'product' => (string) ($quotation->product?->name ?: 'Private Car'),
            'registration' => $registration !== '' ? $registration : 'Not recorded',
            'cover_date' => $coverDate !== '' ? $coverDate : 'Not recorded',
            'insurer' => $kind === 'selected_insurer' ? $insurer : null,
            'missing' => $missing,
            'unmapped' => array_values(array_unique($kept)),
            'notes' => $notes,
            'fields' => $this->transferFields($quotation, $values, $policy, $driver, $cover, $insurer, $kind),
            'xml' => $xml,
            'envelope' => $this->envelope($xml, $destination['branch']),
            'credentials' => [
                'licence_key' => $this->config('licence_key') !== '',
                'mars_reference' => $this->config('mars_reference') !== '',
                'b_number' => $this->config('b_number') !== '',
                'wsdl' => $this->config('wsdl') !== '',
            ],
        ];
    }

    /**
     * A diagnostic create-apm message. It does not read or change a quotation.
     *
     * @param  array<string, string>  $input
     * @return array{xml: string, envelope: string, notes: list<string>, missing: list<string>, branch: string}
     */
    public function prospect(array $input): array
    {
        $forename = trim($input['first_name'] ?? '');
        $surname = trim($input['surname'] ?? '');
        $name = trim($forename.' '.$surname);
        $notes = [
            'This test uses the working create-apm message. It does not rate, take payment, or create a policy.',
        ];
        $missing = [];
        $title = $this->listedCode('uQRTL', trim($input['title'] ?? ''));
        $owner = $this->listedCode('UQR08', trim($input['owner'] ?? ''));
        $keeper = $this->listedCode('UQR08', trim($input['keeper'] ?? ''));
        $ncbType = $this->listedCode('UQR44', trim($input['ncb_type'] ?? ''));
        $policyType = $this->policyType();

        if ($title === '' && trim($input['title'] ?? '') !== '') {
            $missing[] = 'Title is not in the retrieved Open GI title list, so it is not written.';
        }

        if ($owner === '' ) {
            $missing[] = 'Registered owner must be a retrieved QR08 code. The entered value is not sent.';
        }

        if ($keeper === '') {
            $missing[] = 'Registered keeper must be a retrieved QR08 code. The entered value is not sent.';
        }

        if (trim($input['ncb_type'] ?? '') !== '' && $ncbType === '') {
            $missing[] = 'No-claims type is not in the retrieved QR44 list, so it is not written.';
        }

        if ($policyType === null) {
            $missing[] = 'Private Car requires the confirmed policy type PC.';
        }

        if ($this->config('branch', '1') !== '1') {
            $missing[] = 'Transmission is limited to Open GI test branch 1.';
        }

        if (trim($input['county'] ?? '') !== '') {
            $notes[] = 'County stays on the form. No confirmed create-apm field exists, so it is not written.';
        }

        $insurer = trim($input['insurer'] ?? '');

        if ($insurer !== '' && preg_match('/^\d+$/', $insurer) === 1) {
            $insurer = '';
            $notes[] = 'A numeric insurer value is not a confirmed OpenInterchange code, so INSURER is not written.';
        }

        $prospect = array_filter([
            'refno' => '',
            'NAME' => $name,
            'ADDR1' => trim($input['address_line_1'] ?? ''),
            'ADDR2' => trim($input['address_line_2'] ?? ''),
            'ADDR3' => trim($input['town'] ?? ''),
            'PCODE' => trim($input['postcode'] ?? ''),
            'TEL' => trim($input['telephone'] ?? ''),
            'FORENAMES' => $forename,
            'TITLE' => $title,
            'EMAIL' => trim($input['email'] ?? ''),
            'DOB' => trim($input['date_of_birth'] ?? ''),
        ], fn (string $value, string $key): bool => $key === 'refno' || $value !== '', ARRAY_FILTER_USE_BOTH);
        $policy = array_filter([
            'Ptype' => $policyType ?? '',
            'INSURER' => $insurer,
        ], fn (string $value): bool => $value !== '');
        $driver = array_filter([
            'name' => $name,
            'birthdate' => trim($input['date_of_birth'] ?? ''),
            'private.mileage' => trim($input['private_mileage'] ?? ''),
            'business.mileage' => trim($input['business_mileage'] ?? ''),
            'ncb.type' => $ncbType,
            'forenames' => $forename,
            'surname' => $surname,
            'own.ncb' => trim($input['ncb_years'] ?? ''),
        ], fn (string $value): bool => $value !== '');
        $cover = array_filter([
            'rated.postcode' => trim($input['postcode'] ?? ''),
            'cover.date' => trim($input['cover_date'] ?? ''),
            'reg' => trim($input['registration'] ?? ''),
            'owner' => $owner,
            'keeper' => $keeper,
        ], fn (string $value): bool => $value !== '');
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $execute = $dom->createElement('xmlexecute');
        $dom->appendChild($execute);
        $job = $dom->createElement('job');
        $execute->appendChild($job);
        $this->textNode($dom, $job, 'queue', $this->config('queue', '1'));
        $this->textNode($dom, $job, 'branch', '1');
        $parameters = $dom->createElement('parameters');
        $execute->appendChild($parameters);
        $yzt = $dom->createElement('yzt');
        $parameters->appendChild($yzt);
        $this->textNode($dom, $yzt, 'Char20.1', 'create-apm');
        $data = $dom->createElement('apmdata');
        $execute->appendChild($data);
        $prospectNode = $dom->createElement('prospect');
        $data->appendChild($prospectNode);
        $this->group($dom, $prospectNode, 'p.cm', $prospect);
        $policyNode = $dom->createElement('apmpolicy');
        $data->appendChild($policyNode);
        $this->group($dom, $policyNode, 'p.py', $policy);
        $this->group($dom, $policyNode, 'PC', $driver);
        $this->group($dom, $policyNode, 'CF', $cover);

        $xml = $dom->saveXML($execute) ?: '';

        return [
            'xml' => $xml,
            'envelope' => $this->envelope($xml),
            'notes' => $notes,
            'missing' => $missing,
            'branch' => '1',
        ];
    }

    public function wrap(string $xml, string $branch): string
    {
        return $this->envelope($xml, $branch);
    }

    public function redact(string $xml): string
    {
        return (string) preg_replace(
            '/(<(?:licenceKey|marsReference|bNumber)>)(.*?)(<\/(?:licenceKey|marsReference|bNumber)>)/s',
            '$1[redacted]$3',
            $xml,
        );
    }

    private function envelope(string $submission, ?string $branch = null): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $envelope = $dom->createElementNS('http://schemas.xmlsoap.org/soap/envelope/', 'Envelope');
        $dom->appendChild($envelope);
        $body = $dom->createElementNS('http://schemas.xmlsoap.org/soap/envelope/', 'Body');
        $envelope->appendChild($body);
        $stream = $dom->createElementNS('www.opengi.co.uk', 'xStreamMessage');
        $body->appendChild($stream);
        $process = $dom->createElementNS('www.opengi.co.uk', 'processMessage');
        $stream->appendChild($process);
        $this->textNode($dom, $process, 'messageType', 'OICXS');
        $this->textNode($dom, $process, 'branch', $branch ?? $this->config('branch', '1'));
        $this->textNode($dom, $process, 'marsReference', $this->config('mars_reference'));
        $this->textNode($dom, $process, 'bNumber', $this->config('b_number'));
        $this->textNode($dom, $process, 'licenceKey', $this->config('licence_key'));
        $holder = $dom->createElement('xmlSubmission');
        $process->appendChild($holder);
        $inner = new DOMDocument;

        if ($inner->loadXML($submission) === true && $inner->documentElement instanceof DOMElement) {
            $holder->appendChild($dom->importNode($inner->documentElement, true));
        }

        $this->textNode($dom, $process, 'timeout', (string) config('integrations.providers.open_gi_interchange.timeout_seconds', 30));

        return $dom->saveXML() ?: '';
    }

    /**
     * @param  array<string, string>  $values
     */
    private function group(DOMDocument $dom, DOMElement $parent, string $name, array $values): void
    {
        $node = $dom->createElement($name);
        $parent->appendChild($node);

        foreach ($values as $child => $value) {
            $this->textNode($dom, $node, $child, $value);
        }
    }

    private function textNode(DOMDocument $dom, DOMElement $parent, string $name, string $value): void
    {
        $element = $dom->createElement($name);
        $element->appendChild($dom->createTextNode($value));
        $parent->appendChild($element);
    }

    /**
     * @return array<string, mixed>
     */
    private function values(Quotation $quotation): array
    {
        $proposal = $quotation->latestVersion?->proposal_data;
        $proposal = is_array($proposal) ? $proposal : [];
        $risk = is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [];

        if ($quotation->product?->code === 'taxi') {
            foreach ($proposal['answers'] ?? [] as $section) {
                if (is_array($section)) {
                    $risk = array_merge($section, $risk);
                }
            }
        }

        return $risk;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function text(array $values, string $name): string
    {
        $value = $values[$name] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function date(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('d/m/Y');
        }

        $text = trim((string) $value);

        if ($text === '') {
            return '';
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return $parsed instanceof DateTimeImmutable ? $parsed->format('d/m/Y') : '';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function businessUse(array $values): bool
    {
        foreach (['employer_business', 'personal_business', 'another_business', 'carriage_of_goods', 'extended_use'] as $name) {
            if (in_array(strtolower($this->text($values, $name)), ['yes', 'y'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $notes
     * @param  list<string>  $missing
     */
    private function coded(Quotation $quotation, string $listName, string $value, ?string $nvtType, string $label, array &$notes, array &$missing): string
    {
        $resolved = $this->enumerations->resolve($quotation, $listName, $value, $nvtType, $label);

        if ($resolved['note'] !== '') {
            $notes[] = $resolved['note'];
        }

        if ($resolved['error'] !== '') {
            $missing[] = $resolved['error'];
        }

        return $resolved['code'];
    }

    private function abi(Quotation $quotation): string
    {
        $proposal = $quotation->latestVersion?->proposal_data;
        $selection = is_array($proposal) ? ($proposal['motor_risk']['selections']['vehicle_abi_code'] ?? null) : null;

        if (! is_array($selection)) {
            return '';
        }

        return trim((string) ($selection['abi_code'] ?? ''));
    }

    private function selection(Quotation $quotation): ?InsurerQuoteSelection
    {
        $selection = InsurerQuoteSelection::query()
            ->where('quotation_id', $quotation->id)
            ->whereNull('superseded_at')
            ->latest('selected_at')
            ->first();

        return $selection instanceof InsurerQuoteSelection ? $selection : null;
    }

    private function listedCode(string $listName, string $value): string
    {
        if ($value === '') {
            return '';
        }

        $key = $listName."\0".$value;

        if (array_key_exists($key, $this->listedCodes)) {
            return $this->listedCodes[$key];
        }

        if (! array_key_exists($listName, $this->listIds)) {
            $this->listIds[$listName] = HostedQuoteList::query()
                ->withoutGlobalScope(BrandScope::class)
                ->where('list_name', $listName)
                ->where('fetch_status', 'success')
                ->pluck('id');
        }

        $match = HostedQuoteValue::query()
            ->whereIn('hosted_quote_list_id', $this->listIds[$listName])
            ->where(function ($query) use ($value): void {
                $query->where('vt', $value)->orWhere('vt_code', $value);
            })
            ->first();

        return $this->listedCodes[$key] = trim((string) ($match?->vt_code ?? ''));
    }

    /**
     * @return array{branch: string, authorised: bool, brand: string}
     */
    private function destination(Quotation $quotation): array
    {
        $brandName = trim((string) ($quotation->brand?->name ?? ''));

        if ($quotation->product?->code === 'taxi') {
            $route = config('integrations.providers.open_gi_interchange.routes.'.($quotation->brand?->code ?? '').'.taxi');
            $route = is_array($route) ? $route : [];
            $branch = trim((string) ($route['branch'] ?? ''));

            return [
                'branch' => ($route['authorised'] ?? false) === true ? $branch : '',
                'authorised' => ($route['authorised'] ?? false) === true && $branch !== '',
                'brand' => $brandName,
            ];
        }

        return [
            'branch' => $this->config('branch', '1'),
            'authorised' => true,
            'brand' => $brandName,
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, string>  $policy
     * @param  array<string, string>  $driver
     * @param  array<string, string>  $cover
     * @return list<array{label: string, saved: string, result: string}>
     */
    private function transferFields(Quotation $quotation, array $values, array $policy, array $driver, array $cover, ?string $insurer, string $kind): array
    {
        $rows = [];
        $sent = function (string $label, string $saved, bool $written, string $unsupported = '') use (&$rows): void {
            if ($saved === '' && $unsupported === '') {
                return;
            }

            $rows[] = [
                'label' => $label,
                'saved' => $saved !== '' ? 'Saved' : 'Not saved',
                'result' => $written ? 'Sent' : ($unsupported !== '' ? $unsupported : 'Missing or invalid'),
            ];
        };
        $sent('Policy type', (string) ($policy['Ptype'] ?? ''), isset($policy['Ptype']));
        $sent('Licensing authority', $this->text($values, 'licensing_authority'), isset($driver['llauthority']), isset($driver['llauthority']) ? '' : 'Not matched');
        $sent('Private mileage', $this->text($values, 'private_mileage'), isset($driver['private.mileage']));
        $sent('Business mileage', $this->text($values, 'business_mileage'), isset($driver['business.mileage']));
        $sent('No-claims years', $this->text($values, 'ncb_years'), isset($driver['own.ncb']));
        $sent('Registration', $this->text($values, 'registration'), isset($cover['reg']));
        $sent('Cover date', $this->text($values, 'inception_date'), isset($cover['cover.date']));
        $gender = $this->text($values, 'gender');

        if ($gender !== '') {
            $written = $driver['sex'] ?? '';
            $rows[] = [
                'label' => 'Gender',
                'saved' => 'Saved',
                'result' => $written === '' ? 'Not matched' : 'Mapped and sent',
            ];
        }

        $sent('Registered owner', $this->text($values, 'owner'), isset($cover['owner']), isset($cover['owner']) ? '' : 'Not matched');
        $sent('Registered keeper', $this->text($values, 'keeper'), isset($cover['keeper']), isset($cover['keeper']) ? '' : 'Not matched');

        foreach ([
            'Make' => ['make', 'Prepared for the comprehensive transfer as CF/make. Not included in this verified transfer.'],
            'Model' => ['model', 'Prepared for the comprehensive transfer as CF/model. Not included in this verified transfer.'],
            'Vehicle use' => ['usage', 'Awaiting an Open GI enumeration. Not included in this verified transfer.'],
            'Annual mileage' => ['annual_mileage', 'Private and business mileage are sent separately. No separate annual-mileage element is confirmed.'],
            'Occupation' => ['occupation', 'Awaiting the Open GI UQR35 enumeration for PC/ft.occup. The NVT occupation code is not sent.'],
            'Claims' => ['claims', 'Awaiting a repeating claims frame. A No answer is not sent as a record.'],
            'Convictions' => ['convictions', 'Awaiting a repeating convictions frame. A No answer is not sent as a record.'],
            'Driving licence' => ['licence_type', 'Awaiting one stored UQR05 description. The licence date is prepared for the comprehensive transfer as PC/dateobt.'],
        ] as $label => [$name, $result]) {
            $saved = $this->text($values, $name);

            if ($saved !== '') {
                $rows[] = [
                    'label' => $label,
                    'saved' => 'Saved',
                    'result' => $result,
                ];
            }
        }

        if ($kind === 'selected_insurer' && filled($insurer)) {
            $rows[] = [
                'label' => 'Selected insurer',
                'saved' => 'Saved',
                'result' => 'Kept in Eòlas. p.py/INSURER was rejected and is not sent. NEGX/insurer can carry the insurer name on the comprehensive transfer.',
            ];
        }

        if ($quotation->product?->code === 'taxi') {
            $rows[] = [
                'label' => 'NEGX and EC',
                'saved' => 'Selected quotation',
                'result' => 'Prepared for the comprehensive transfer. Not included in this verified transfer.',
            ];
            $rows[] = [
                'label' => 'TEMP and GD',
                'saved' => 'Not used',
                'result' => 'No confirmed create-apm destination. Not sent.',
            ];
        }

        return $rows;
    }

    private function policyType(?Quotation $quotation = null): ?string
    {
        if ($quotation?->product?->code === 'taxi') {
            return 'TX';
        }

        $type = strtoupper($this->config('private_car_policy_type'));

        if ($type === '' || $type === 'TX') {
            return null;
        }

        return $type;
    }

    private function config(string $key, string $default = ''): string
    {
        $value = config('integrations.providers.open_gi_interchange.'.$key, $default);

        return is_scalar($value) ? trim((string) $value) : $default;
    }
}
