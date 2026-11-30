<?php

declare(strict_types=1);

/**
 * Independent OpenInterchange create-apm runner.
 *
 * Offline by default. It does not call Eòlas reference allocation.
 * Credentials are read from the application environment only when a live
 * branch-1 send is confirmed, and they are never written to the results.
 */

if (PHP_SAPI !== 'cli') {
    if (PHP_SAPI === 'cli-server') {
        http_response_code(404);
    }

    fwrite(STDERR, "This runner is command-line only.\n");
    exit(1);
}

const WSDL = 'https://openinterchange.openecommerce.co.uk/OpenInterchange/OpenInterchange?wsdl';
const SERVICE = 'OpenInterchange';
const PORT = 'OpenInterchangePort';
const OPERATION = 'processMessage';
const MESSAGE_TYPE = 'OICXS';
const ACTION = 'create-apm';
const BRANCH = '1';
const QUEUE = '1';

$root = __DIR__;
$application = dirname($root);
$options = getopt('', ['send-test-branch', 'confirm:']);
$live = array_key_exists('send-test-branch', $options);

try {
    $fixture = loadFixture($root.'/test-data.json');
    $submission = buildSubmission($fixture);
    $inspection = inspectRequest($submission);
    $run = nextRun($root.'/results');
    $destination = $root.'/results/'.$run;

    if (! is_dir($destination) && ! mkdir($destination, 0700, true) && ! is_dir($destination)) {
        throw new RuntimeException('The result directory could not be created.');
    }

    if ($live) {
        $outcome = sendOnce($application, $submission, $fixture, $options['confirm'] ?? null);
    } else {
        $outcome = [
            'soap_call_made' => false,
            'transport_result' => 'not contacted',
            'response_xml' => (string) file_get_contents($root.'/fixtures/offline-response.xml'),
            'error' => null,
            'timed_out' => false,
        ];
    }

    $sanitisedResponse = redact($outcome['response_xml']);
    $parsed = parseResponse($sanitisedResponse);
    $providerReference = $live && $parsed['business_result'] === 'OK' ? $parsed['broker_reference'] : null;
    $providerPolicy = $live && $parsed['business_result'] === 'OK' ? $parsed['policy_reference'] : null;
    $confirmed = $live && $providerReference !== null && $parsed['business_result'] === 'OK' && ! $outcome['timed_out'];
    $conclusion = conclude($live, $inspection['reference_supplied_in_request'], $confirmed, $outcome['timed_out']);
    $historical = historical($root.'/results/comparison/historical-references.json');

    $parsedResult = [
        'mode' => $live ? 'live-test-branch' : 'offline',
        'soap_call_made' => $outcome['soap_call_made'],
        'branch' => BRANCH,
        'action' => ACTION,
        'business_result' => $live ? $parsed['business_result'] : null,
        'broker_reference' => $providerReference,
        'prospect_policy_reference' => $providerPolicy,
        'reference_supplied_in_request' => $inspection['reference_supplied_in_request'],
        'reference_received_from_provider' => $confirmed,
        'confirmed' => $confirmed,
        'fixture_reference_ignored' => $live ? null : $parsed['broker_reference'],
        'transport_result' => $outcome['transport_result'],
        'timed_out' => $outcome['timed_out'],
        'validation_errors' => $parsed['errors'],
        'retried' => false,
    ];
    $verification = [
        'fixture_id' => $fixture['fixture_id'],
        'product' => $fixture['risk']['product'],
        'product_type' => $fixture['risk']['policy_type'],
        'wsdl' => WSDL,
        'service' => SERVICE,
        'port' => PORT,
        'operation' => OPERATION,
        'message_type' => MESSAGE_TYPE,
        'queue' => QUEUE,
        'refno_empty' => $inspection['refno_empty'],
        'broker_reference_found_in_request' => $inspection['broker_reference_found_in_request'],
        'request_reference_leaves' => $inspection['reference_leaves'],
        'soap_parameter_names' => ['messageType', 'branch', 'marsReference', 'bNumber', 'licenceKey', 'xmlSubmission', 'timeout'],
        'soap_parameters_include_a_reference' => false,
        'eolas_reference_generator_invoked' => false,
        'parser_inserts_local_reference_when_missing' => false,
        'credentials_written' => false,
        'conclusion' => $conclusion['code'],
        'conclusion_detail' => $conclusion['detail'],
        'historical_comparison' => $historical,
    ];

    file_put_contents($destination.'/request.xml', $submission);
    file_put_contents($destination.'/response.xml', $sanitisedResponse);
    file_put_contents($destination.'/parsed-result.json', jsonEncode($parsedResult));
    file_put_contents($destination.'/verification-report.json', jsonEncode($verification + $parsedResult));
    file_put_contents($destination.'/report.html', reportHtml($run, $submission, $sanitisedResponse, $parsedResult, $verification));
    file_put_contents($root.'/results/index.html', indexHtml($root.'/results'));

    if ($live && $outcome['response_xml'] !== '') {
        $private = $root.'/results/private';

        if (! is_dir($private) && ! mkdir($private, 0700, true) && ! is_dir($private)) {
            throw new RuntimeException('The private result directory could not be created.');
        }

        $privateFile = $private.'/'.$run.'-response.xml';
        file_put_contents($privateFile, $outcome['response_xml']);
        chmod($privateFile, 0600);
    }

    fwrite(STDOUT, $conclusion['detail'].PHP_EOL);
    fwrite(STDOUT, 'Result: '.$destination.PHP_EOL);
    exit($outcome['timed_out'] ? 2 : 0);
} catch (Throwable $exception) {
    fwrite(STDERR, safeText($exception->getMessage()).PHP_EOL);
    exit(1);
}

/**
 * @return array{fixture_id: string, customer: array<string, string>, address: array<string, string>, risk: array<string, string>}
 */
function loadFixture(string $path): array
{
    $decoded = json_decode((string) file_get_contents($path), true);

    if (! is_array($decoded) || ! isset($decoded['customer'], $decoded['address'], $decoded['risk'])) {
        throw new RuntimeException('The test fixture could not be read.');
    }

    foreach (['customer', 'address', 'risk'] as $group) {
        foreach ($decoded[$group] as $value) {
            if (! is_string($value)) {
                throw new RuntimeException('The test fixture contains a value that is not text.');
            }
        }
    }

    if (($decoded['reference_submitted'] ?? '') !== '') {
        throw new RuntimeException('The fixture must leave the broker reference empty.');
    }

    return $decoded;
}

/**
 * @param  array{fixture_id: string, customer: array<string, string>, address: array<string, string>, risk: array<string, string>}  $fixture
 */
function buildSubmission(array $fixture): string
{
    $customer = $fixture['customer'];
    $address = $fixture['address'];
    $risk = $fixture['risk'];
    $name = trim($customer['first_name'].' '.$customer['surname']);
    $writer = new XMLWriter;
    $writer->openMemory();
    $writer->startDocument('1.0', 'UTF-8');
    $writer->setIndent(true);
    $writer->startElement('xmlexecute');
    $writer->startElement('job');
    writeText($writer, 'queue', QUEUE);
    writeText($writer, 'branch', BRANCH);
    $writer->endElement();
    $writer->startElement('parameters');
    $writer->startElement('yzt');
    writeText($writer, 'Char20.1', ACTION);
    $writer->endElement();
    $writer->endElement();
    $writer->startElement('apmdata');
    $writer->startElement('prospect');
    $writer->startElement('p.cm');
    writeText($writer, 'refno', '');
    writeOptional($writer, 'NAME', $name);
    writeOptional($writer, 'ADDR1', $address['line_1']);
    writeOptional($writer, 'ADDR2', $address['line_2']);
    writeOptional($writer, 'ADDR3', $address['town']);
    writeOptional($writer, 'PCODE', $address['postcode']);
    writeOptional($writer, 'TEL', $customer['telephone']);
    writeOptional($writer, 'FORENAMES', $customer['first_name']);
    writeOptional($writer, 'TITLE', $customer['title']);
    writeOptional($writer, 'EMAIL', $customer['email']);
    writeOptional($writer, 'DOB', $customer['date_of_birth']);
    writeOptional($writer, 'MAR', $customer['marital_status']);
    writeOptional($writer, 'SEX', $customer['gender']);
    $writer->endElement();
    $writer->endElement();
    $writer->startElement('apmpolicy');
    $writer->startElement('p.py');
    writeOptional($writer, 'Ptype', $risk['policy_type']);
    writeOptional($writer, 'INSURER', $risk['insurer']);
    $writer->endElement();
    $writer->startElement('PC');
    writeOptional($writer, 'sex', $customer['gender']);
    writeOptional($writer, 'name', $name);
    writeOptional($writer, 'birthdate', $customer['date_of_birth']);
    writeOptional($writer, 'private.mileage', $risk['private_mileage']);
    writeOptional($writer, 'business.mileage', $risk['business_mileage']);
    writeOptional($writer, 'ncb.type', $risk['ncb_type']);
    writeOptional($writer, 'forenames', $customer['first_name']);
    writeOptional($writer, 'surname', $customer['surname']);
    writeOptional($writer, 'own.ncb', $risk['ncb_years']);
    $writer->endElement();
    $writer->startElement('CF');
    writeOptional($writer, 'rated.postcode', $address['postcode']);
    writeOptional($writer, 'protected.bonus', $risk['ncb_protection']);
    writeOptional($writer, 'cover.date', $risk['cover_date']);
    writeOptional($writer, 'reg', $risk['registration']);
    writeOptional($writer, 'owner', $risk['owner']);
    writeOptional($writer, 'keeper', $risk['keeper']);
    $writer->endElement();
    $writer->endElement();
    $writer->endElement();
    $writer->endDocument();

    return $writer->outputMemory();
}

function writeText(XMLWriter $writer, string $name, string $value): void
{
    $writer->startElement($name);
    $writer->text($value);
    $writer->endElement();
}

function writeOptional(XMLWriter $writer, string $name, string $value): void
{
    if ($name !== 'refno' && trim($value) === '') {
        return;
    }

    writeText($writer, $name, $value);
}

/**
 * @return array{refno_empty: bool, reference_supplied_in_request: bool, broker_reference_found_in_request: bool, reference_leaves: list<string>}
 */
function inspectRequest(string $xml): array
{
    $document = new DOMDocument;

    if (@$document->loadXML($xml) !== true) {
        throw new RuntimeException('The generated request could not be read.');
    }

    $refno = $document->getElementsByTagName('refno')->item(0);
    $empty = $refno instanceof DOMElement && trim($refno->textContent) === '';
    $leaves = [];

    foreach ($document->getElementsByTagName('*') as $node) {
        if (! $node instanceof DOMElement || $node->getElementsByTagName('*')->length > 0) {
            continue;
        }

        $value = trim($node->textContent);

        if ($value !== '' && preg_match('/^[A-Z]{4}[0-9]{2,}/', $value) === 1) {
            $leaves[] = $node->localName;
        }
    }

    if (! $empty) {
        throw new RuntimeException('The generated request does not have an empty refno.');
    }

    return [
        'refno_empty' => true,
        'reference_supplied_in_request' => $leaves !== [],
        'broker_reference_found_in_request' => $leaves !== [],
        'reference_leaves' => $leaves,
    ];
}

/**
 * @param  array{fixture_id: string, customer: array<string, string>, risk: array<string, string>}  $fixture
 * @return array{soap_call_made: bool, transport_result: string, response_xml: string, error: ?string, timed_out: bool}
 */
function sendOnce(string $application, string $submission, array $fixture, mixed $confirm): array
{
    $credentials = credentials($application);

    if ($credentials['branch'] !== BRANCH || $credentials['wsdl'] !== WSDL) {
        throw new RuntimeException('Live mode is limited to the verified branch 1 WSDL.');
    }

    foreach (['mars', 'b_number', 'licence'] as $name) {
        if ($credentials[$name] === '') {
            throw new RuntimeException('A required credential is not configured. Its value was not printed.');
        }
    }

    $customer = trim($fixture['customer']['first_name'].' '.$fixture['customer']['surname']);
    fwrite(STDOUT, "WSDL: ".WSDL.PHP_EOL);
    fwrite(STDOUT, "Branch: ".BRANCH.PHP_EOL);
    fwrite(STDOUT, "Queue: ".QUEUE.PHP_EOL);
    fwrite(STDOUT, "Operation: ".OPERATION.PHP_EOL);
    fwrite(STDOUT, "Action: ".ACTION.PHP_EOL);
    fwrite(STDOUT, "Fixture: ".$fixture['fixture_id'].PHP_EOL);
    fwrite(STDOUT, "Customer: ".$customer.PHP_EOL);
    fwrite(STDOUT, "Product: ".$fixture['risk']['product'].' / '.$fixture['risk']['policy_type'].PHP_EOL);
    fwrite(STDOUT, "Reference submitted: empty".PHP_EOL);
    fwrite(STDOUT, "Credentials: configured and not displayed".PHP_EOL);
    fwrite(STDOUT, "Type YES to send one request. Anything else cancels it.".PHP_EOL);

    $answer = is_string($confirm) ? $confirm : (stream_isatty(STDIN) ? trim((string) fgets(STDIN)) : '');

    if ($answer !== 'YES') {
        throw new RuntimeException('The live request was not confirmed.');
    }

    $timeout = max(1, $credentials['timeout']);
    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
        'http' => [
            'timeout' => $timeout,
        ],
    ]);
    $client = new SoapClient(WSDL, [
        'trace' => true,
        'exceptions' => true,
        'cache_wsdl' => WSDL_CACHE_NONE,
        'connection_timeout' => $timeout,
        'stream_context' => $context,
    ]);

    try {
        $client->__soapCall(OPERATION, [[
            'messageType' => MESSAGE_TYPE,
            'branch' => BRANCH,
            'marsReference' => $credentials['mars'],
            'bNumber' => $credentials['b_number'],
            'licenceKey' => $credentials['licence'],
            'xmlSubmission' => $submission,
            'timeout' => $timeout,
        ]]);
    } catch (SoapFault $exception) {
        $response = (string) $client->__getLastResponse();

        if ($response !== '' && ! str_contains($response, 'Fault')) {
            return [
                'soap_call_made' => true,
                'transport_result' => 'soap response received',
                'response_xml' => $response,
                'error' => null,
                'timed_out' => false,
            ];
        }

        return [
            'soap_call_made' => true,
            'transport_result' => 'soap fault',
            'response_xml' => $response,
            'error' => safeText($exception->faultstring),
            'timed_out' => timedOut($exception),
        ];
    } catch (Throwable $exception) {
        return [
            'soap_call_made' => true,
            'transport_result' => timedOut($exception) ? 'timed out' : 'transport error',
            'response_xml' => '',
            'error' => safeText($exception->getMessage()),
            'timed_out' => timedOut($exception),
        ];
    }

    return [
        'soap_call_made' => true,
        'transport_result' => 'soap response received',
        'response_xml' => (string) $client->__getLastResponse(),
        'error' => null,
        'timed_out' => false,
    ];
}

/**
 * @return array{wsdl: string, branch: string, mars: string, b_number: string, licence: string, timeout: int}
 */
function credentials(string $application): array
{
    require $application.'/vendor/autoload.php';
    $app = require $application.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $config = config('integrations.providers.open_gi_interchange');

    return [
        'wsdl' => trim((string) ($config['wsdl'] ?? '')),
        'branch' => trim((string) ($config['branch'] ?? '')),
        'mars' => trim((string) ($config['mars_reference'] ?? '')),
        'b_number' => trim((string) ($config['b_number'] ?? '')),
        'licence' => trim((string) ($config['licence_key'] ?? '')),
        'timeout' => (int) ($config['timeout_seconds'] ?? 45),
    ];
}

/**
 * @return array{business_result: ?string, broker_reference: ?string, policy_reference: ?string, errors: list<string>}
 */
function parseResponse(string $xml): array
{
    $empty = ['business_result' => null, 'broker_reference' => null, 'policy_reference' => null, 'errors' => []];

    if (trim($xml) === '') {
        return $empty;
    }

    $document = new DOMDocument;

    if (@$document->loadXML($xml) !== true) {
        return $empty;
    }

    $documents = [$document];
    $returned = $document->getElementsByTagName('return');

    if ($returned->length === 1 && str_contains($returned->item(0)?->textContent ?? '', '<')) {
        $inner = new DOMDocument;

        if (@$inner->loadXML((string) $returned->item(0)?->textContent) === true) {
            $documents[] = $inner;
        }
    }

    $result = null;
    $references = [];
    $policies = [];
    $errors = [];

    foreach ($documents as $item) {
        foreach ($item->getElementsByTagName('result') as $node) {
            $value = trim($node->textContent);

            if ($value !== '' && $node->getElementsByTagName('*')->length === 0) {
                $result = $value;
            }
        }

        foreach (['refno', 'APMPolicyReference', 'BrokerReference', 'brokerReference', 'policyRef'] as $name) {
            foreach ($item->getElementsByTagName($name) as $node) {
                $value = trim($node->textContent);

                if ($value !== '') {
                    $references[$value] = $value;
                }
            }
        }

        foreach ($item->getElementsByTagName('polref') as $node) {
            $value = trim($node->textContent);

            if ($value !== '') {
                $policies[$value] = $value;
            }
        }

        foreach ($item->getElementsByTagName('error') as $node) {
            $value = trim($node->textContent);

            if ($value !== '') {
                $errors[] = $value;
            }
        }
    }

    return [
        'business_result' => $result,
        'broker_reference' => count($references) === 1 ? array_values($references)[0] : null,
        'policy_reference' => count($policies) === 1 ? array_values($policies)[0] : null,
        'errors' => $errors,
    ];
}

/**
 * @return array{code: string, detail: string}
 */
function conclude(bool $live, bool $supplied, bool $confirmed, bool $timedOut): array
{
    if (! $live) {
        return [
            'code' => 'uncertain',
            'detail' => 'Reference provenance uncertain. Offline mode did not contact Open GI, and the fixture reference was not accepted as a provider reference.',
        ];
    }

    if ($supplied) {
        return [
            'code' => 'submitted',
            'detail' => 'Reference was submitted by the test request.',
        ];
    }

    if ($timedOut) {
        return [
            'code' => 'uncertain',
            'detail' => 'Reference provenance uncertain. The request timed out and was not retried.',
        ];
    }

    if ($confirmed) {
        return [
            'code' => 'provider',
            'detail' => 'Reference came from Open GI. The submitted refno was empty.',
        ];
    }

    return [
        'code' => 'uncertain',
        'detail' => 'Reference provenance uncertain. Open GI did not return one accepted broker reference.',
    ];
}

function redact(string $xml): string
{
    return (string) preg_replace(
        '/(<(?:licenceKey|marsReference|bNumber)>)(.*?)(<\/(?:licenceKey|marsReference|bNumber)>)/s',
        '$1[redacted]$3',
        $xml,
    );
}

function safeText(string $text): string
{
    $text = (string) preg_replace('/(licenceKey|marsReference|bNumber|password|licence)[^<\\s]*/i', '$1', $text);

    return trim((string) preg_replace('/\\s+/', ' ', $text));
}

function timedOut(Throwable $exception): bool
{
    $text = strtolower($exception->getMessage());

    return str_contains($text, 'timed out') || str_contains($text, 'timeout');
}

function nextRun(string $results): string
{
    $highest = 0;

    foreach (glob($results.'/test-*', GLOB_ONLYDIR) ?: [] as $directory) {
        if (preg_match('/test-(\\d+)$/', $directory, $matches) === 1) {
            $highest = max($highest, (int) $matches[1]);
        }
    }

    return 'test-'.str_pad((string) ($highest + 1), 3, '0', STR_PAD_LEFT);
}

/**
 * @return array<string, mixed>
 */
function historical(string $path): array
{
    $decoded = json_decode((string) file_get_contents($path), true);

    return is_array($decoded) ? $decoded : [];
}

/**
 * @param  array<string, mixed>  $value
 */
function jsonEncode(array $value): string
{
    $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

    if (! is_string($json)) {
        throw new RuntimeException('The result could not be written.');
    }

    return $json.PHP_EOL;
}

/**
 * @param  array<string, mixed>  $parsed
 * @param  array<string, mixed>  $verification
 */
function reportHtml(string $run, string $request, string $response, array $parsed, array $verification): string
{
    $conclusion = (string) $verification['conclusion'];
    $labels = [
        'provider' => 'Reference came from Open GI',
        'submitted' => 'Reference was submitted by Eòlas',
        'uncertain' => 'Reference provenance uncertain',
    ];
    $historicalRows = '';

    foreach ($verification['historical_comparison']['records'] ?? [] as $record) {
        if (! is_array($record)) {
            continue;
        }

        $historicalRows .= '<tr><td>'.h((string) ($record['quotation_reference'] ?? '')).'</td><td>'.h((string) ($record['saved_broker_reference'] ?? '')).'</td><td>'.h((string) ($record['provenance'] ?? '')).'</td><td>'.h((string) ($record['provenance_detail'] ?? $record['note'] ?? '')).'</td></tr>';
    }

    return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>OpenInterchange '.h($run).'</title><link rel="stylesheet" href="../../report.css"></head><body><main><header><h1>OpenInterchange reference test</h1><p>'.h($run).' · '.h((string) $parsed['mode']).'</p></header>'
        .'<section><h2>Conclusion</h2><div class="conclusion '.h($conclusion).'">'.h($labels[$conclusion] ?? 'Reference provenance uncertain').'</div><p>'.h((string) $verification['conclusion_detail']).'</p></section>'
        .'<section><h2>Connection</h2><dl><dt>WSDL</dt><dd>'.h(WSDL).'</dd><dt>Branch</dt><dd>'.h(BRANCH).'</dd><dt>SOAP operation</dt><dd>'.h(OPERATION).'</dd><dt>Transport result</dt><dd>'.h((string) $parsed['transport_result']).'</dd></dl></section>'
        .'<section><h2>Request</h2><dl><dt>Fixture</dt><dd>'.h((string) $verification['fixture_id']).'</dd><dt>Product type</dt><dd>'.h((string) $verification['product_type']).'</dd><dt>Reference submitted</dt><dd>'.($verification['refno_empty'] === true ? 'Empty refno' : 'Not empty').'</dd></dl><pre>'.h($request).'</pre></section>'
        .'<section><h2>Response</h2><dl><dt>Business result</dt><dd>'.h((string) ($parsed['business_result'] ?? 'Not a live result')).'</dd><dt>Broker reference</dt><dd>'.h((string) ($parsed['broker_reference'] ?? 'None accepted')).'</dd><dt>Prospect policy reference</dt><dd>'.h((string) ($parsed['prospect_policy_reference'] ?? 'None accepted')).'</dd><dt>Validation errors</dt><dd>'.h($parsed['validation_errors'] === [] ? 'None' : implode('; ', $parsed['validation_errors'])).'</dd></dl><pre>'.h($response).'</pre></section>'
        .'<section><h2>Stored Eòlas transfers</h2><p>'.h((string) ($verification['historical_comparison']['allocation_observation'] ?? '')).'</p><table><thead><tr><th>Quotation</th><th>Saved reference</th><th>Provenance</th><th>Evidence</th></tr></thead><tbody>'.$historicalRows.'</tbody></table></section>'
        .'</main></body></html>';
}

function indexHtml(string $results): string
{
    $links = '';

    foreach (array_reverse(glob($results.'/test-*', GLOB_ONLYDIR) ?: []) as $directory) {
        $name = basename($directory);
        $links .= '<li><a href="'.h($name).'/report.html">'.h($name).'</a></li>';
    }

    return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>OpenInterchange tests</title><link rel="stylesheet" href="../report.css"></head><body><main><header><h1>OpenInterchange tests</h1><p>Saved sanitised results. This page does not contact Open GI.</p></header><section><ul>'.$links.'</ul><p><a href="comparison/historical-references.json">Historical reference comparison</a></p></section></main></body></html>';
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
