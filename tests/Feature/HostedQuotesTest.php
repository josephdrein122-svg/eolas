<?php

namespace Tests\Feature;

use App\Integrations\HostedQuotes\HostedQuotesAudit;
use App\Integrations\HostedQuotes\HostedQuotesClient;
use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\HostedQuotes\HostedQuotesException;
use App\Integrations\HostedQuotes\HostedQuotesExchange;
use App\Integrations\HostedQuotes\HostedQuotesMotorQuotePermit;
use App\Integrations\HostedQuotes\HostedQuotesRatingAdapter;
use App\Integrations\HostedQuotes\HostedQuotesRequestXml;
use App\Integrations\HostedQuotes\HostedQuotesResponseParser;
use App\Integrations\HostedQuotes\HostedQuotesSchemeService;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Integrations\HostedQuotes\HostedQuotesSingleUsePermit;
use App\Integrations\HostedQuotes\HostedQuotesTransport;
use App\Integrations\HostedQuotes\HostedQuotesVehicleResponse;
use App\Integrations\HostedQuotes\SoapHostedQuotesTransport;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\HostedQuoteConfiguration;
use App\Models\HostedQuoteList;
use App\Models\HostedQuoteScheme;
use App\Models\HostedQuoteValue;
use App\Models\IntegrationAuditEvent;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Motor\MotorAbiFieldRequests;
use App\Services\Motor\MotorAnswerReview;
use App\Services\Motor\MotorEnumerationRetrieval;
use App\Services\Motor\MotorFieldRetrieval;
use App\Services\Motor\MotorListOptions;
use App\Services\Motor\MotorQuotePreparation;
use App\Services\Motor\MotorRiskXml;
use App\Services\Motor\MotorSchemaReport;
use App\Services\Motor\MotorUatQuotePackage;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HostedQuotesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
            InsuranceCatalogueSeeder::class,
        ]);

        config([
            'integrations.providers.hosted_quotes.external_calls_authorised' => false,
            'integrations.providers.hosted_quotes.accounts.riviera_group.requestor_id' => 'REQ-RIV',
            'integrations.providers.hosted_quotes.accounts.riviera_group.broker_reference' => '',
            'integrations.providers.hosted_quotes.brands.G2I.requestor_id' => '',
            'integrations.providers.hosted_quotes.retry_times' => 2,
        ]);
    }

    public function test_request_xml_is_an_escaped_string_and_is_not_sent_without_authorisation(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $xml = app(HostedQuotesRequestXml::class)->listNames('REQ&RIV', 'Motor', 'UK');

        $this->assertStringStartsWith('<Request>', $xml);
        $this->assertStringContainsString('<RequestorID>REQ&amp;RIV</RequestorID>', $xml);
        $this->assertStringNotContainsString('&amp;amp;', $xml);
        $this->assertStringNotContainsString('Envelope', $xml);

        $transport = $this->transport();
        $this->app->instance(HostedQuotesTransport::class, $transport);

        $this->expectException(HostedQuotesException::class);
        $this->expectExceptionMessage('No request was sent');

        try {
            app(HostedQuotesClient::class)->getListNames($riviera, 'Motor');
        } finally {
            $this->assertSame([], $transport->calls);
        }
    }

    public function test_an_authorised_read_sends_request_xml_as_a_string_and_retries_a_soap_fault(): void
    {
        config(['integrations.providers.hosted_quotes.external_calls_authorised' => true]);
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $transport = $this->transport(failFirst: true);
        $this->app->instance(HostedQuotesTransport::class, $transport);

        $xml = app(HostedQuotesClient::class)->getListNames($riviera, 'Motor');

        $this->assertStringContainsString('<List>UQR01</List>', $xml);
        $this->assertCount(2, $transport->calls);
        $this->assertSame('getListNames', $transport->calls[0]['operation']);
        $this->assertIsString($transport->calls[0]['parameters']['requestXML']);
        $this->assertStringContainsString('<Product>Motor</Product>', $transport->calls[0]['parameters']['requestXML']);
        $this->assertNotNull(IntegrationAuditEvent::query()->where('operation', 'getListNames')->where('status', 'ok')->first());
    }

    public function test_quote_and_scheme_calls_do_not_leave_the_server(): void
    {
        config(['integrations.providers.hosted_quotes.external_calls_authorised' => true]);
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $transport = $this->transport();
        $this->app->instance(HostedQuotesTransport::class, $transport);
        $client = app(HostedQuotesClient::class);

        try {
            $client->getQuote($riviera, 'Home');
            $this->fail('A Home quote was sent.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('quote_not_authorised', $exception->classification);
        }

        try {
            $client->getSchemes($riviera, 'Motor');
            $this->fail('A getSchemes request was sent.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('request_unverified', $exception->classification);
        }

        $this->assertSame([], $transport->calls);
    }

    public function test_one_riviera_motor_scheme_lookup_is_sent_only_after_the_single_use_grant(): void
    {
        config([
            'integrations.providers.hosted_quotes.external_calls_authorised' => false,
            'integrations.providers.hosted_quotes.enumeration_retrieval_authorised' => false,
            'integrations.providers.hosted_quotes.environment' => 'uat',
            'integrations.providers.hosted_quotes.endpoint.uat' => 'https://openquote.openecommerce.co.uk/OpenQuote/HostedQuotes',
        ]);

        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $transport = new class implements HostedQuotesTransport
        {
            /** @var list<array{operation: string, parameters: array<string, string>}> */
            public array $calls = [];

            public function call(string $operation, array $parameters): string
            {
                $this->calls[] = ['operation' => $operation, 'parameters' => $parameters];

                return (string) file_get_contents(base_path('tests/Fixtures/HostedQuotes/schemes-motor.xml'));
            }
        };
        $this->app->instance(HostedQuotesTransport::class, $transport);
        $client = app(HostedQuotesClient::class);

        try {
            $client->getSchemes($riviera, 'Motor');
            $this->fail('A scheme lookup was sent before the grant.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('request_unverified', $exception->classification);
        }

        app(HostedQuotesSingleUsePermit::class)->grantRivieraMotorSchemes(app(HostedQuotesSettings::class));
        $xml = $client->getSchemes($riviera, 'Motor');
        app(HostedQuotesSchemeService::class)->importProvider($riviera, 'Motor', $xml);

        $this->assertCount(1, $transport->calls);
        $this->assertSame('getSchemes', $transport->calls[0]['operation']);
        $request = $transport->calls[0]['parameters']['requestXML'];
        $this->assertStringContainsString('<Product>Motor</Product>', $request);
        $this->assertStringContainsString('<Country>UK</Country>', $request);
        $this->assertStringContainsString('<RequestorID>REQ-RIV</RequestorID>', $request);
        $this->assertStringNotContainsString('<BrokerReference>', $request);
        $this->assertStringNotContainsString('<ListName>', $request);
        $this->assertStringNotContainsString('<Quote', $request);
        $this->assertSame('hPDI', HostedQuoteScheme::query()->where('brand_id', $riviera->id)->where('metadata->source', 'provider')->where('scheme_reference', 'hPDI')->firstOrFail()->scheme_reference);

        try {
            $client->getSchemes($riviera, 'Motor');
            $this->fail('A second scheme lookup was sent.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('request_unverified', $exception->classification);
        }

        $this->app->forgetInstance(HostedQuotesSingleUsePermit::class);
        app(HostedQuotesSingleUsePermit::class)->grantRivieraMotorSchemes(app(HostedQuotesSettings::class));

        try {
            $client->getSchemes($allSport, 'Motor');
            $this->fail('An All Sport scheme lookup was sent.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('request_unverified', $exception->classification);
        }

        $this->assertCount(1, $transport->calls);
        $this->assertFalse(config('integrations.providers.hosted_quotes.external_calls_authorised'));

        $quote = app(HostedQuotesRequestXml::class)->motorQuote('REQ-RIV', 'BROKER-REF', 'QTE-RIV-000099');
        $this->assertStringContainsString('Id="QTE-RIV-000099"', $quote);
        $this->assertStringContainsString('<BrokerReference>BROKER-REF</BrokerReference>', $quote);
        $this->assertStringNotContainsString('Id="BROKER-REF"', $quote);
        $this->assertStringNotContainsString('<BrokerReference>QTE-RIV-000099</BrokerReference>', $quote);

        $fields = app(MotorAbiFieldRequests::class)->prepared();
        $this->assertSame('Vehicle/Owner', $fields[0]['path']);
        $this->assertSame('Person/Incident/ClmType', $fields[array_key_last($fields)]['path']);
        $this->assertStringContainsString('<Field>Vehicle/FuelType</Field>', $fields[3]['request']);
        $this->assertStringContainsString('<BrokerReference>[configured]</BrokerReference>', $fields[3]['request']);
        $this->assertStringNotContainsString('REQ-RIV', $fields[3]['request']);
        $this->assertCount(1, $transport->calls);
    }

    public function test_a_field_lookup_is_stored_separately_and_stops_after_the_first_failure(): void
    {
        config([
            'integrations.providers.hosted_quotes.external_calls_authorised' => false,
            'integrations.providers.hosted_quotes.enumeration_retrieval_authorised' => false,
            'integrations.providers.hosted_quotes.environment' => 'uat',
            'integrations.providers.hosted_quotes.endpoint.uat' => 'https://openquote.openecommerce.co.uk/OpenQuote/HostedQuotes',
            'integrations.providers.hosted_quotes.accounts.riviera_group.broker_reference' => 'BROKER-REF',
        ]);

        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        app(HostedQuotesEnumerationService::class)->replaceValues($riviera, 'Motor', 'UQR08', '', [
            ['abi_code' => '', 'abi_description' => '', 'vt' => '8', 'vt_code' => 'PRO', 'vt_description' => 'Proposer'],
        ], [], 'provider');

        $owner = <<<'XML'
<Response><List abiListName="27" ogiListName="UQR08"><ListItem abiCode="01" abiDescription="Proposer" vt="1" vtCode="P" vtDescription="Proposer"/><ListItem abiCode="02" abiDescription="Spouse" vt="2" vtCode="S" vtDescription="Spouse"/></List></Response>
XML;
        $transport = new class($owner) implements HostedQuotesTransport
        {
            /** @var list<array{operation: string, parameters: array<string, string>}> */
            public array $calls = [];

            public function __construct(private string $owner) {}

            public function call(string $operation, array $parameters): string
            {
                $this->calls[] = ['operation' => $operation, 'parameters' => $parameters];

                if (count($this->calls) > 1) {
                    throw new HostedQuotesException('provider_error', 'Open GI returned an error. The quotation was not changed.', '4410', false, 'Field rejected');
                }

                return $this->owner;
            }
        };
        $this->app->instance(HostedQuotesTransport::class, $transport);

        $results = app(MotorFieldRetrieval::class)->retrieveApproved($riviera);

        $this->assertCount(2, $results);
        $this->assertSame('success', $results[0]['outcome']);
        $this->assertSame('Vehicle/Owner', $results[0]['path']);
        $this->assertSame(2, $results[0]['abi_count']);
        $this->assertSame('failed', $results[1]['outcome']);
        $this->assertSame('Vehicle/Keeper', $results[1]['path']);
        $this->assertSame('4410', $results[1]['code']);
        $this->assertCount(2, $transport->calls);
        $request = $transport->calls[0]['parameters']['requestXML'];
        $this->assertStringContainsString('<Field>Vehicle/Owner</Field>', $request);
        $this->assertStringContainsString('<StyleID>0</StyleID>', $request);
        $this->assertStringContainsString('<BrokerReference>BROKER-REF</BrokerReference>', $request);
        $this->assertStringNotContainsString('<ListName>', $request);
        $this->assertSame(['01' => 'Proposer', '02' => 'Spouse'], app(HostedQuotesEnumerationService::class)->providerFieldOptions($riviera, 'Motor', 'Vehicle/Owner'));
        $this->assertSame(['PRO' => 'Proposer'], app(HostedQuotesEnumerationService::class)->providerOptions($riviera, 'Motor', 'UQR08'));
        $this->assertSame([], app(HostedQuotesEnumerationService::class)->providerFieldOptions($riviera, 'Motor', 'Vehicle/Keeper'));

        $lists = app(MotorListOptions::class);
        $this->assertArrayNotHasKey('owner', $lists->selections($riviera, ['owner' => 'Proposer']));
        $selected = $lists->selections($riviera, ['owner' => '01']);
        $this->assertSame('01', $selected['owner']['abi_code']);
        $kept = $lists->keepStored($riviera, ['owner' => 'policyholder'], ['owner' => '']);
        $this->assertSame('policyholder', $kept['owner']);
        $this->assertFalse(config('integrations.providers.hosted_quotes.external_calls_authorised'));
        $this->assertTrue(app(HostedQuotesSingleUsePermit::class)->consumed());
    }

    public function test_an_owner_diagnostic_uses_the_request_override_and_leaves_the_configured_reference(): void
    {
        config([
            'integrations.providers.hosted_quotes.external_calls_authorised' => false,
            'integrations.providers.hosted_quotes.enumeration_retrieval_authorised' => false,
            'integrations.providers.hosted_quotes.environment' => 'uat',
            'integrations.providers.hosted_quotes.endpoint.uat' => 'https://openquote.openecommerce.co.uk/OpenQuote/HostedQuotes',
            'integrations.providers.hosted_quotes.accounts.riviera_group.broker_reference' => 'BROKER-REF',
        ]);

        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        app(HostedQuotesEnumerationService::class)->replaceValues($riviera, 'Motor', 'UQR08', 'Vehicle/Owner', [
            ['abi_code' => '', 'abi_description' => '', 'vt' => '8', 'vt_code' => 'PRO', 'vt_description' => 'Proposer'],
        ], [], 'provider');
        app(HostedQuotesEnumerationService::class)->recordProviderFailure($riviera, 'Motor', 'field:Vehicle/Owner', 'Vehicle/Owner', 'Earlier failure', '3001');

        $owner = <<<'XML'
<Response><List abiListName="27" ogiListName="UQR08"><ListItem abiCode="01" abiDescription="Proposer" vt="1" vtCode="P" vtDescription="Proposer"/></List></Response>
XML;
        $transport = new class($owner) implements HostedQuotesTransport
        {
            /** @var list<array{operation: string, parameters: array<string, string>}> */
            public array $calls = [];

            public function __construct(private string $owner) {}

            public function call(string $operation, array $parameters): string
            {
                $this->calls[] = ['operation' => $operation, 'parameters' => $parameters];

                return $this->owner;
            }
        };
        $this->app->instance(HostedQuotesTransport::class, $transport);

        $result = app(MotorFieldRetrieval::class)->retrieveOwnerDiagnostic($riviera, 'HIST-REF');

        $this->assertSame('success', $result['outcome']);
        $this->assertSame(1, $result['abi_count']);
        $this->assertSame('01', $result['values'][0]['abi_code']);
        $this->assertCount(1, $transport->calls);
        $this->assertStringContainsString('<BrokerReference>HIST-REF</BrokerReference>', $transport->calls[0]['parameters']['requestXML']);
        $this->assertStringNotContainsString('BROKER-REF', $transport->calls[0]['parameters']['requestXML']);
        $this->assertSame('BROKER-REF', app(HostedQuotesSettings::class)->brokerReference($riviera));
        $this->assertSame([], app(HostedQuotesEnumerationService::class)->providerFieldOptions($riviera, 'Motor', 'Vehicle/Owner'));
        $this->assertSame(['PRO' => 'Proposer'], app(HostedQuotesEnumerationService::class)->providerOptions($riviera, 'Motor', 'UQR08'));
        $this->assertSame('provider_error', HostedQuoteList::query()->where('list_name', 'field:Vehicle/Owner')->firstOrFail()->fetch_status);
        $diagnostic = HostedQuoteList::query()->where('list_name', 'diagnostic:Vehicle/Owner')->firstOrFail();
        $this->assertSame('success', $diagnostic->fetch_status);
        $this->assertSame('01', $diagnostic->values()->firstOrFail()->abi_code);
        $this->assertSame('diagnostic', $diagnostic->metadata['source']);
        $this->assertFalse(config('integrations.providers.hosted_quotes.external_calls_authorised'));
        $this->assertTrue(app(HostedQuotesSingleUsePermit::class)->consumed());
        $this->assertFalse(app(HostedQuotesSingleUsePermit::class)->armed());
    }

    public function test_a_diagnostic_owner_list_can_be_promoted_without_changing_the_generic_list(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $service = app(HostedQuotesEnumerationService::class);
        $service->replaceValues($riviera, 'Motor', 'UQR08', 'Vehicle/Owner', [
            ['abi_code' => '', 'abi_description' => '', 'vt' => '8', 'vt_code' => 'PRO', 'vt_description' => 'Proposer'],
        ], [], 'provider');
        $service->storeDiagnosticFieldList($riviera, 'Motor', 'Vehicle/Owner', <<<'XML'
<Response><List abiListName="27" ogiListName="UQR08"><ListItem abiCode="01" abiDescription="Proposer" vt="1" vtCode="P" vtDescription="Proposer"/><ListItem abiCode="8" abiDescription="Son or Daughter" vt="18" vtCode="Ch" vtDescription="Child"/></List></Response>
XML, '200');

        $promoted = $service->promoteDiagnosticFieldList($riviera, 'Motor', 'Vehicle/Owner');

        $this->assertTrue($promoted['promoted']);
        $this->assertSame(2, $promoted['abi_count']);
        $this->assertSame(['01' => 'Proposer', '8' => 'Child'], $service->providerFieldOptions($riviera, 'Motor', 'Vehicle/Owner'));
        $fieldList = HostedQuoteList::query()->where('list_name', 'field:Vehicle/Owner')->firstOrFail();
        $child = $fieldList->values()->where('abi_code', '8')->firstOrFail();
        $this->assertSame('Son or Daughter', $child->abi_description);
        $this->assertSame('Ch', $child->vt_code);
        $this->assertSame('01', $fieldList->values()->where('abi_code', '01')->firstOrFail()->abi_code);
        $this->assertSame(['PRO' => 'Proposer'], $service->providerOptions($riviera, 'Motor', 'UQR08'));
        $lists = app(MotorListOptions::class);
        $this->assertArrayNotHasKey('owner', $lists->selections($riviera, ['owner' => 'Proposer']));
        $selected = $lists->selections($riviera, ['owner' => '01']);
        $this->assertSame('01', $selected['owner']['abi_code']);
        $built = app(MotorRiskXml::class)->build(['owner' => '01'], null, null, ['owner' => $selected['owner']]);
        $this->assertStringContainsString('abiCode="01"', $built['xml']);
        $this->assertStringNotContainsString('vt=', $built['xml']);
    }

    public function test_a_limited_field_retrieval_sends_only_the_named_path(): void
    {
        config([
            'integrations.providers.hosted_quotes.external_calls_authorised' => false,
            'integrations.providers.hosted_quotes.enumeration_retrieval_authorised' => false,
            'integrations.providers.hosted_quotes.environment' => 'uat',
            'integrations.providers.hosted_quotes.endpoint.uat' => 'https://openquote.openecommerce.co.uk/OpenQuote/HostedQuotes',
            'integrations.providers.hosted_quotes.accounts.riviera_group.broker_reference' => 'BROKER-REF',
        ]);
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $transport = new class implements HostedQuotesTransport
        {
            /** @var list<string> */
            public array $fields = [];

            public function call(string $operation, array $parameters): string
            {
                $this->fields[] = (string) ($parameters['requestXML'] ?? '');

                return '<Response><List abiListName="2" ogiListName="UQR30"><ListItem abiCode="01" abiDescription="Comprehensive" vt="1" vtCode="01" vtDescription="Comprehensive"/></List></Response>';
            }
        };
        $this->app->instance(HostedQuotesTransport::class, $transport);

        $results = app(MotorFieldRetrieval::class)->retrieveApproved($riviera, ['Vehicle/CoverType']);

        $this->assertCount(1, $results);
        $this->assertSame('success', $results[0]['outcome']);
        $this->assertSame('Vehicle/CoverType', $results[0]['path']);
        $this->assertCount(1, $transport->fields);
        $this->assertStringContainsString('<Field>Vehicle/CoverType</Field>', $transport->fields[0]);
        $this->assertStringNotContainsString('Vehicle/Owner', $transport->fields[0]);
        $this->assertStringContainsString('<BrokerReference>BROKER-REF</BrokerReference>', $transport->fields[0]);
        $this->assertSame(['01' => 'Comprehensive'], app(HostedQuotesEnumerationService::class)->providerFieldOptions($riviera, 'Motor', 'Vehicle/CoverType'));
    }

    public function test_error_3009_is_not_treated_as_invalid_xml(): void
    {
        $parser = app(HostedQuotesResponseParser::class);

        try {
            $parser->parse(file_get_contents(base_path('tests/Fixtures/HostedQuotes/home-list-names-3009.xml')) ?: '');
            $this->fail('Error 3009 was accepted.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('not_activated', $exception->classification);
            $this->assertSame('3009', $exception->providerCode);
            $this->assertStringNotContainsString('XML', $exception->getMessage());
        }

        $this->expectException(HostedQuotesException::class);
        $parser->parse('<Response>');
    }

    public function test_soap_parameters_must_be_strings(): void
    {
        $this->expectException(HostedQuotesException::class);
        app(SoapHostedQuotesTransport::class)->assertStringParameters(['requestXML' => ['Request' => []]]);
    }

    public function test_recorded_fixtures_cache_codes_without_an_external_call(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $summary = app(HostedQuotesEnumerationService::class)->importRecordedFixtures($riviera);

        $occupation = HostedQuoteValue::query()->where('abi_code', '001')->firstOrFail();
        $this->assertSame('001', $occupation->abi_code);
        $this->assertSame('Abattoir Worker', $occupation->abi_description);
        $this->assertNotSame(1, $occupation->abi_code);
        $this->assertTrue(app(HostedQuotesEnumerationService::class)->contains($riviera, 'Motor', 'uQR35', '001'));
        $this->assertTrue(app(HostedQuotesEnumerationService::class)->contains($allSport, 'Motor', 'uQR35', '001'));
        $this->assertFalse(app(HostedQuotesEnumerationService::class)->contains(Brand::query()->where('code', 'G2I')->firstOrFail(), 'Motor', 'uQR35', '001'));
        $this->assertSame(0, HostedQuoteList::query()->where('brand_id', $allSport->id)->count());
        $this->assertFalse(app(HostedQuotesEnumerationService::class)->contains($riviera, 'Home', 'uQR35', '001'));
        $this->assertSame(0, HostedQuoteList::query()->where('brand_id', $riviera->id)->where('ogi_product', 'Home')->count());
        $this->assertSame('hPDI', HostedQuoteScheme::query()->where('brand_id', $riviera->id)->where('scheme_reference', 'hPDI')->firstOrFail()->scheme_reference);
        $this->assertFalse(HostedQuoteConfiguration::query()->where('brand_id', $riviera->id)->where('ogi_product', 'Home')->firstOrFail()->rating_authorised);
        $this->assertNotEmpty($summary['created']);

        $list = HostedQuoteList::query()->where('list_name', 'uQR35')->firstOrFail();
        $customer = Customer::query()->create([
            'brand_id' => $riviera->id,
            'legal_entity_id' => $riviera->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-OGI-001',
            'status' => 'active',
            'display_name' => 'Home fixture',
        ]);
        $quotation = Quotation::query()->create([
            'brand_id' => $riviera->id,
            'legal_entity_id' => $riviera->legal_entity_id,
            'customer_id' => $customer->id,
            'product_id' => Product::query()->where('code', 'home')->firstOrFail()->id,
            'reference' => 'QTE-OGI-001',
            'status' => 'draft',
            'source' => 'agent',
            'inception_date' => '2026-12-01',
            'currency' => 'GBP',
        ]);
        $version = $quotation->versions()->create([
            'version_number' => 1,
            'status' => 'draft',
            'proposal_data' => ['selected_code' => '002', 'selected_description' => 'Example occupation'],
        ]);
        $changes = app(HostedQuotesEnumerationService::class)->replaceValues($riviera, 'Motor', 'uQR35', 'Person/Occupation/OccType', [
            ['abi_code' => '001', 'abi_description' => 'Abattoir worker revised', 'vt' => '1', 'vt_code' => 'Aba', 'vt_description' => 'Abattoir worker revised'],
            ['abi_code' => 'C89', 'abi_description' => 'Zoology Consultant', 'vt' => '1531', 'vt_code' => 'ZoC', 'vt_description' => 'Zoology Consultant'],
        ]);

        $this->assertContains('uQR35:001|Aba', $changes['changed']);
        $this->assertContains('uQR35:002|ExO', $changes['removed']);
        $this->assertSame('retired', HostedQuoteValue::query()->where('hosted_quote_list_id', $list->id)->where('abi_code', '002')->firstOrFail()->status);
        $this->assertSame('001', HostedQuoteValue::query()->where('hosted_quote_list_id', $list->id)->where('abi_code', '001')->firstOrFail()->abi_code);
        $this->assertSame('002', $version->fresh()->proposal_data['selected_code']);

        $before = HostedQuoteValue::query()->count();
        $kept = app(HostedQuotesEnumerationService::class)->applyResponseWithoutReplacingOnFailure(
            $riviera,
            'Motor',
            file_get_contents(base_path('tests/Fixtures/HostedQuotes/home-list-names-3009.xml')) ?: '',
        );
        $this->assertFalse($kept);
        $this->assertSame($before, HostedQuoteValue::query()->count());
        $this->assertSame('active', HostedQuoteValue::query()->where('abi_code', '001')->firstOrFail()->status);

        $stored = app(HostedQuotesEnumerationService::class)->storeVerifiedListNames(
            $riviera,
            'Motor',
            file_get_contents(base_path('tests/Fixtures/HostedQuotes/motor-list-names.xml')) ?: '',
        );
        $this->assertContains('uQR35', $stored['absent']);
        $this->assertSame('active', HostedQuoteValue::query()->where('abi_code', '001')->firstOrFail()->status);
        $this->assertSame('002', $version->fresh()->proposal_data['selected_code']);

        $this->assertSame('kept', app(HostedQuotesEnumerationService::class)->scheduledRefresh($riviera));
        $this->artisan('hosted-quotes:refresh')->assertSuccessful();
        $this->assertNotNull(IntegrationAuditEvent::query()->where('operation', 'getListNames')->where('status', 'not_authorised')->first());
    }

    public function test_audit_storage_redacts_the_requestor_and_broker_reference(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        config(['integrations.providers.hosted_quotes.accounts.riviera_group.broker_reference' => 'BROKER-SECRET']);

        app(HostedQuotesAudit::class)->record(
            $riviera,
            'getListNames',
            'not_activated',
            'Home',
            'This Open GI product is not activated for the configured broker arrangement.',
            12,
            '3009',
            'Arrangement REQ-RIV and BROKER-SECRET is not activated',
        );

        $stored = json_encode(IntegrationAuditEvent::query()->firstOrFail()->response_meta);
        $this->assertStringNotContainsString('REQ-RIV', (string) $stored);
        $this->assertStringNotContainsString('BROKER-SECRET', (string) $stored);
        $this->assertStringContainsString('3009', (string) $stored);
    }

    public function test_motor_rating_stays_disabled_and_the_schema_names_its_lists(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $result = app(HostedQuotesRatingAdapter::class)->motor($riviera);
        $report = app(MotorSchemaReport::class);

        $this->assertFalse($result['called']);
        $this->assertFalse($result['authorised']);
        $this->assertSame('Vehicle/Owner', collect($report->rows())->firstWhere('eolas', 'owner')['path']);
        $this->assertSame('UQR08', collect($report->rows())->firstWhere('eolas', 'owner')['list']);
        $this->assertStringContainsString('daytime', implode(' ', $report->absent()));
        $this->assertSame([], app(HostedQuotesEnumerationService::class)->activeOptions($riviera, 'Motor', 'UQR08'));
    }

    public function test_motor_enumeration_retrieval_stays_off_and_plain_risk_xml_can_be_built_offline(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $administrator = $this->staff('super-administrator', $riviera);
        $transport = $this->transport();
        $this->app->instance(HostedQuotesTransport::class, $transport);
        app(HostedQuotesEnumerationService::class)->importRecordedFixtures($riviera);

        $customer = Customer::query()->create([
            'brand_id' => $riviera->id,
            'legal_entity_id' => $riviera->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-MOTOR-XML',
            'status' => 'active',
            'display_name' => 'Casey Driver',
            'first_name' => 'Casey',
            'last_name' => 'Driver',
        ]);
        $quotation = Quotation::query()->create([
            'brand_id' => $riviera->id,
            'legal_entity_id' => $riviera->legal_entity_id,
            'customer_id' => $customer->id,
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'reference' => 'QTE-MOTOR-XML',
            'status' => 'draft',
            'source' => 'agent',
            'currency' => 'GBP',
        ]);
        $version = $quotation->versions()->create([
            'version_number' => 1,
            'status' => 'draft',
            'proposal_data' => ['motor_risk' => ['values' => ['owner' => 'policyholder', 'registration' => 'RV12CAR']]],
        ]);

        $this->actingAs($administrator)
            ->get(route('integrations.hosted-quotes'))
            ->assertOk()
            ->assertSee('getList')
            ->assertSee('UQR08')
            ->assertSee('Motor')
            ->assertSee('[configured]')
            ->assertSee('HOSTED_QUOTES_ENUMERATION_RETRIEVAL is off')
            ->assertSee('HOSTED_QUOTES_EXTERNAL_CALLS is off')
            ->assertSee('Enumeration retrieval')
            ->assertSee('Not authorised')
            ->assertDontSee('REQ-RIV');

        $this->actingAs($administrator)
            ->post(route('integrations.hosted-quotes.motor-enumerations'), ['list_name' => 'UQR08'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Motor enumeration retrieval is not authorised. No external request was sent.');

        $this->assertSame(
            ['motor_risk' => ['values' => ['owner' => 'policyholder', 'registration' => 'RV12CAR']]],
            $version->fresh()->proposal_data,
        );

        $this->actingAs($administrator)
            ->post(route('integrations.hosted-quotes.motor-enumerations'), [])
            ->assertSessionHasErrors('list_name');

        $this->assertSame([], $transport->calls);
        $this->assertSame([], app(HostedQuotesEnumerationService::class)->activeOptions($riviera, 'Motor', 'UQR35'));
        $this->assertNotEmpty(app(HostedQuotesEnumerationService::class)->activeOptions($riviera, 'Motor', 'uQR35'));

        $field = ['name' => 'occupation', 'type' => 'text', 'rules' => ['nullable', 'string'], 'ogi_list' => 'UQR35', 'options' => []];
        $applied = app(MotorListOptions::class)->apply($riviera, $field);
        $this->assertSame('text', $applied['type']);
        $this->assertArrayNotHasKey('001', $applied['options'] ?? []);

        $built = app(MotorRiskXml::class)->build([
            'registration' => 'RV12CAR',
            'vehicle_value' => '5000',
            'engine_size' => '1598',
            'ncb_years' => '3',
            'private_mileage' => '8000',
            'business_mileage' => '2000',
            'voluntary_excess' => '250',
            'inception_date' => '2026-12-01',
            'owner' => 'policyholder',
            'claims' => 'yes',
            'claim_value' => '400',
            'claim_date' => '2024-01-02',
        ], 'Casey', 'Driver');

        $this->assertStringContainsString('<Registration>RV12CAR</Registration>', $built['xml']);
        $this->assertStringContainsString('<CoverDate>01/12/2026</CoverDate>', $built['xml']);
        $this->assertStringContainsString('<PrivateMileage>8000</PrivateMileage>', $built['xml']);
        $this->assertStringContainsString('<ClaimValue>400</ClaimValue>', $built['xml']);
        $this->assertStringNotContainsString('Owner', $built['xml']);
        $this->assertStringNotContainsString('ClaimDate', $built['xml']);
        $this->assertStringNotContainsString('policyholder', $built['xml']);

        $xsd = resource_path('schemas/open-gi/HostedQuoteRiskMotor.xsd');

        if (is_file($xsd)) {
            config(['integrations.providers.hosted_quotes.motor_xsd' => $xsd]);
            $checked = app(MotorRiskXml::class)->build([
                'registration' => 'RV12CAR',
                'inception_date' => '2026-12-01',
                'private_mileage' => '8000',
            ], 'Casey', 'Driver');
            $this->assertTrue($checked['schema_valid'], implode(' ', $checked['schema_errors']));
        }

        $prepared = app(MotorQuotePreparation::class)->prepare($quotation->fresh(['product', 'customer', 'latestVersion', 'brand']));

        $this->assertFalse($prepared['submitted']);
        $this->assertFalse($prepared['authorised']);
        $this->assertStringContainsString('RV12CAR', $prepared['xml']);
        $this->assertSame([], $transport->calls);
    }

    public function test_home_rating_stays_disabled(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $result = app(HostedQuotesRatingAdapter::class)->home($riviera);

        $this->assertFalse($result['called']);
        $this->assertFalse($result['authorised']);
        $this->assertStringContainsString('HostedQuoteRiskHome.xsd', implode(' ', $result['blockers']));
    }

    public function test_an_administrator_can_store_fixtures_and_a_sales_agent_cannot(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $administrator = $this->staff('super-administrator', $riviera);
        $agent = $this->staff('sales-agent', $riviera);
        $transport = $this->transport();
        $this->app->instance(HostedQuotesTransport::class, $transport);

        $this->actingAs($agent)->get(route('integrations.hosted-quotes'))->assertForbidden();
        $this->actingAs($agent)->post(route('integrations.hosted-quotes.refresh'))->assertForbidden();

        $this->actingAs($administrator)
            ->get(route('integrations.hosted-quotes'))
            ->assertOk()
            ->assertSee('RequestorID')
            ->assertSee('Configured on the server')
            ->assertSee('BrokerReference')
            ->assertSee('Not configured')
            ->assertSee('HostedQuoteRiskHome.xsd was not found')
            ->assertDontSee('REQ-RIV');

        $this->actingAs($administrator)
            ->post(route('integrations.hosted-quotes.refresh'))
            ->assertRedirect()
            ->assertSessionHas('status', 'Recorded Open GI fixtures were stored. No external request was sent.');

        $this->actingAs($administrator)
            ->get(route('integrations.hosted-quotes'))
            ->assertOk()
            ->assertSee('P02_PREVPAYMENT')
            ->assertSee('001')
            ->assertSee('uQRTL')
            ->assertSee('hPDI')
            ->assertDontSee('REQ-RIV');

        $this->actingAs($administrator)
            ->post(route('integrations.hosted-quotes.motor-list-names'))
            ->assertRedirect()
            ->assertSessionHas('status', 'External Open GI calls are not authorised. No request was sent.');

        $this->assertSame([], $transport->calls);
        $this->assertSame(0, HostedQuoteList::query()->where('ogi_product', 'Home')->count());
        $this->assertSame('001', HostedQuoteValue::query()->where('abi_code', '001')->value('abi_code'));
    }

    public function test_a_field_lookup_requires_a_configured_broker_reference(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $transport = $this->transport();
        $this->app->instance(HostedQuotesTransport::class, $transport);

        try {
            app(HostedQuotesClient::class)->getListByField($riviera, 'Motor', 'Person/Occupation/OccType');
            $this->fail('A field lookup was sent without a BrokerReference.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('broker_reference_missing', $exception->classification);
        }

        $this->assertSame([], $transport->calls);
    }

    public function test_one_authorised_motor_list_is_stored_and_coded_xml_stays_out(): void
    {
        config([
            'integrations.providers.hosted_quotes.enumeration_retrieval_authorised' => true,
            'integrations.providers.hosted_quotes.external_calls_authorised' => true,
        ]);
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $administrator = $this->staff('super-administrator', $riviera);
        $transport = new class implements HostedQuotesTransport
        {
            /** @var list<array{operation: string, parameters: array<string, string>}> */
            public array $calls = [];

            public function call(string $operation, array $parameters): string
            {
                $this->calls[] = ['operation' => $operation, 'parameters' => $parameters];

                return <<<'XML'
<Response>
    <List abiListName="27" ogiListName="UQR08">
        <ListItem abiCode="1" abiDescription="Proposer" vt="8" vtCode="PRO" vtDescription="Proposer"/>
    </List>
</Response>
XML;
            }
        };
        $this->app->instance(HostedQuotesTransport::class, $transport);

        $customer = Customer::query()->create([
            'brand_id' => $riviera->id,
            'legal_entity_id' => $riviera->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-LIST-KEEP',
            'status' => 'active',
            'display_name' => 'Casey Driver',
            'first_name' => 'Casey',
            'last_name' => 'Driver',
        ]);
        $quotation = Quotation::query()->create([
            'brand_id' => $riviera->id,
            'legal_entity_id' => $riviera->legal_entity_id,
            'customer_id' => $customer->id,
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'reference' => 'QTE-LIST-KEEP',
            'status' => 'draft',
            'source' => 'agent',
            'currency' => 'GBP',
        ]);
        $version = $quotation->versions()->create([
            'version_number' => 1,
            'status' => 'draft',
            'proposal_data' => ['motor_risk' => ['values' => ['owner' => 'policyholder']]],
        ]);

        $this->actingAs($administrator)
            ->post(route('integrations.hosted-quotes.motor-enumerations'), ['list_name' => 'UQR08'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Motor list values were stored.');

        $this->assertSame(
            ['motor_risk' => ['values' => ['owner' => 'policyholder']]],
            $version->fresh()->proposal_data,
        );

        $this->assertCount(1, $transport->calls);
        $this->assertSame('getList', $transport->calls[0]['operation']);
        $this->assertStringContainsString('<ListName>UQR08</ListName>', $transport->calls[0]['parameters']['requestXML']);
        $this->assertStringNotContainsString('UQR35', $transport->calls[0]['parameters']['requestXML']);

        $list = HostedQuoteList::query()->where('list_name', 'UQR08')->firstOrFail();
        $this->assertSame('provider', $list->source);
        $value = $list->values()->where('abi_code', '1')->firstOrFail();
        $this->assertSame('8', $value->vt);
        $this->assertSame('PRO', $value->vt_code);
        $this->assertSame([], app(HostedQuotesEnumerationService::class)->activeOptions($riviera, 'Motor', 'UQR35'));

        $owner = app(MotorListOptions::class)->apply($riviera, [
            'name' => 'owner',
            'type' => 'select',
            'rules' => ['nullable', 'string'],
            'ogi_list' => 'UQR08',
            'options' => ['policyholder' => 'Policyholder'],
            'provider_unverified' => true,
        ]);
        $this->assertSame(['1' => 'Proposer'], $owner['options']);

        $disclosure = app(MotorListOptions::class)->apply($riviera, [
            'name' => 'vehicle_modified',
            'type' => 'select',
            'rules' => ['nullable', 'string'],
            'ogi_list' => 'UQR19',
            'options' => ['no' => 'No', 'yes' => 'Yes'],
            'local_yes_no' => true,
        ]);
        $this->assertSame(['no' => 'No', 'yes' => 'Yes'], $disclosure['options']);

        $built = app(MotorRiskXml::class)->build([
            'owner' => '1',
            'date_of_birth' => '1980-04-02',
        ]);
        $this->assertStringNotContainsString('Owner', $built['xml']);
        $this->assertStringContainsString('<DateOfBirth>02/04/1980</DateOfBirth>', $built['xml']);
        $this->assertStringNotContainsString('abiCode', $built['xml']);
    }

    public function test_a_single_use_permit_sends_one_riviera_uqr08_lookup_and_blocks_every_other_call(): void
    {
        $this->assertFalse(config('integrations.providers.hosted_quotes.external_calls_authorised'));
        $this->assertFalse(config('integrations.providers.hosted_quotes.enumeration_retrieval_authorised'));

        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $transport = new class implements HostedQuotesTransport
        {
            /** @var list<array{operation: string, parameters: array<string, string>}> */
            public array $calls = [];

            public string $response = <<<'XML'
<Response>
    <List abiListName="27" ogiListName="UQR08">
        <ListItem abiCode="001" abiDescription="Proposer" vt="08" vtCode="PRO" vtDescription="Proposer"/>
    </List>
</Response>
XML;

            public function call(string $operation, array $parameters): string
            {
                $this->calls[] = ['operation' => $operation, 'parameters' => $parameters];

                return $this->response;
            }
        };
        $this->app->instance(HostedQuotesTransport::class, $transport);
        $permit = app(HostedQuotesSingleUsePermit::class);
        $permit->grantRivieraUqr08(app(HostedQuotesSettings::class));

        try {
            app(HostedQuotesClient::class)->getQuote($riviera, 'Home');
            $this->fail('A quotation was sent during the list lookup.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('quote_not_authorised', $exception->classification);
        }

        try {
            app(HostedQuotesClient::class)->getListNames($riviera, 'Motor');
            $this->fail('A list-name request was sent.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('not_authorised', $exception->classification);
        }

        $blocked = app(MotorEnumerationRetrieval::class)->retrieve($allSport, 'UQR08');
        $this->assertFalse($blocked['called']);
        $this->assertSame([], $transport->calls);

        $otherList = app(MotorEnumerationRetrieval::class)->retrieve($riviera, 'UQR33');
        $this->assertFalse($otherList['called']);
        $this->assertSame([], $transport->calls);

        $customer = Customer::query()->create([
            'brand_id' => $riviera->id,
            'legal_entity_id' => $riviera->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-UQR08-KEEP',
            'status' => 'active',
            'display_name' => 'Casey Driver',
            'first_name' => 'Casey',
            'last_name' => 'Driver',
        ]);
        $quotation = Quotation::query()->create([
            'brand_id' => $riviera->id,
            'legal_entity_id' => $riviera->legal_entity_id,
            'customer_id' => $customer->id,
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'reference' => 'QTE-UQR08-KEEP',
            'status' => 'draft',
            'source' => 'agent',
            'currency' => 'GBP',
        ]);
        $version = $quotation->versions()->create([
            'version_number' => 1,
            'status' => 'draft',
            'proposal_data' => ['motor_risk' => ['values' => ['owner' => 'policyholder']]],
        ]);

        $stored = app(MotorEnumerationRetrieval::class)->retrieve($riviera, 'UQR08');

        $this->assertTrue($stored['called']);
        $this->assertNull($stored['reason']);
        $this->assertCount(1, $transport->calls);
        $this->assertSame('getList', $transport->calls[0]['operation']);
        $this->assertStringContainsString('<ListName>UQR08</ListName>', $transport->calls[0]['parameters']['requestXML']);
        $this->assertStringNotContainsString('<Field>', $transport->calls[0]['parameters']['requestXML']);

        $value = HostedQuoteValue::query()->where('abi_code', '001')->firstOrFail();
        $this->assertSame('001', $value->abi_code);
        $this->assertSame('08', $value->vt);
        $this->assertSame('PRO', $value->vt_code);
        $this->assertSame('UQR08', $value->list->list_name);
        $this->assertSame(
            ['motor_risk' => ['values' => ['owner' => 'policyholder']]],
            $version->fresh()->proposal_data,
        );

        $repeat = app(MotorEnumerationRetrieval::class)->retrieve($riviera, 'UQR08');
        $this->assertFalse($repeat['called']);
        $this->assertCount(1, $transport->calls);
        $this->assertFalse($permit->armed());
        $this->assertFalse(config('integrations.providers.hosted_quotes.external_calls_authorised'));
        $this->assertFalse(config('integrations.providers.hosted_quotes.enumeration_retrieval_authorised'));

        $permit->revoke();
    }

    public function test_a_prepared_motor_list_can_be_armed_without_sending_a_request(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $permit = app(HostedQuotesSingleUsePermit::class);
        $settings = app(HostedQuotesSettings::class);
        $permit->grantRivieraMotorList($settings, 'UQR33');
        $builder = app(HostedQuotesRequestXml::class);

        $this->assertTrue($permit->allowsRetrieval($riviera, 'UQR33'));
        $this->assertFalse($permit->allowsRetrieval($riviera, 'UQR08'));
        $this->assertFalse($permit->allowsRetrieval($allSport, 'UQR33'));
        $this->assertTrue($permit->allowsCall($riviera, 'getList', 'Motor', $builder->listByName('REQ-RIV', 'Motor', 'UQR33')));
        $this->assertFalse($permit->allowsCall($riviera, 'getList', 'Motor', $builder->listByName('REQ-RIV', 'Motor', 'UQR08')));
        $this->assertFalse($permit->allowsCall($riviera, 'getQuote', 'Motor', $builder->listByName('REQ-RIV', 'Motor', 'UQR33')));
        $this->assertSame(0, app(HostedQuotesExchange::class)->soapCalls);

        try {
            $permit->grantRivieraMotorList($settings, 'UQR99');
            $this->fail('A list outside the queue was granted.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('not_authorised', $exception->classification);
        }

        $this->assertTrue($permit->armed());

        try {
            $permit->grantRivieraMotorList($settings, 'UQR30');
            $this->fail('A second list was armed before the first permit was used.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('not_authorised', $exception->classification);
        }

        $this->assertTrue($permit->allowsRetrieval($riviera, 'UQR33'));
        $permit->consume();
        $permit->grantRivieraMotorList($settings, 'UQR30');
        $this->assertTrue($permit->allowsRetrieval($riviera, 'UQR30'));
        $this->assertFalse($permit->allowsRetrieval($riviera, 'UQR33'));
        $this->assertSame(0, app(HostedQuotesExchange::class)->soapCalls);
        $permit->revoke();
        $this->assertFalse($permit->armed());
    }

    public function test_an_open_gi_error_is_shown_without_replacing_a_successful_list_or_a_fixture(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $service = app(HostedQuotesEnumerationService::class);
        $service->replaceValues($riviera, 'Motor', 'UQR33', 'Vehicle/NightLocation', [[
            'abi_code' => '01',
            'abi_description' => 'Locked garage',
            'vt' => '4',
            'vt_code' => 'G0',
            'vt_description' => 'Locked garage',
        ]], [], 'provider');
        $service->replaceValues($riviera, 'Motor', 'UQR30', 'Vehicle/CoverType', [[
            'abi_code' => 'FIX',
            'abi_description' => 'Fixture cover',
            'vt' => '1',
            'vt_code' => 'FIX',
            'vt_description' => 'Fixture cover',
        ]], [], 'fixture');
        $success = HostedQuoteList::query()->where('list_name', 'UQR33')->where('source', 'provider')->firstOrFail();
        $refreshed = $success->last_success_at?->toIso8601String();

        $transport = new class implements HostedQuotesTransport
        {
            public int $calls = 0;

            public function call(string $operation, array $parameters): string
            {
                $this->calls++;

                return <<<'XML'
<Response><Error><Id>3009</Id><Message>the aggregator, broker and product combination is not activated</Message></Error></Response>
XML;
            }
        };
        $this->app->instance(HostedQuotesTransport::class, $transport);
        $permit = app(HostedQuotesSingleUsePermit::class);
        $settings = app(HostedQuotesSettings::class);
        $permit->grantRivieraMotorList($settings, 'UQR33');

        $failed = app(MotorEnumerationRetrieval::class)->retrieve($riviera, 'UQR33');
        $this->assertTrue($failed['called'] || ($failed['provider_code'] ?? null) === '3009');
        $this->assertSame(1, $transport->calls);
        $this->assertFalse($permit->armed());

        $summary = $service->providerSummary($riviera, 'Motor', 'UQR33');
        $success->refresh();
        $this->assertTrue($summary['retrieved']);
        $this->assertSame(1, $summary['count']);
        $this->assertSame('Retrieved', $summary['status']);
        $this->assertStringContainsString('3009', (string) $summary['error']);
        $this->assertSame('provider', $success->source);
        $this->assertSame('success', $success->fetch_status);
        $this->assertSame($refreshed, $success->last_success_at?->toIso8601String());
        $this->assertSame('01', $summary['values'][0]['abi_code']);

        $permit->grantRivieraMotorList($settings, 'UQR30');
        app(MotorEnumerationRetrieval::class)->retrieve($riviera, 'UQR30');
        $fixture = HostedQuoteList::query()->where('list_name', 'UQR30')->firstOrFail();
        $cover = $service->providerSummary($riviera, 'Motor', 'UQR30');
        $this->assertSame('fixture', $fixture->source);
        $this->assertSame(0, $cover['count']);
        $this->assertSame('Open GI error', $cover['status']);
        $this->assertSame([], $cover['values']);
        $this->assertSame(2, $transport->calls);
        $this->assertFalse(config('integrations.providers.hosted_quotes.external_calls_authorised'));
        $this->assertFalse(config('integrations.providers.hosted_quotes.enumeration_retrieval_authorised'));
    }

    private function transport(bool $failFirst = false): HostedQuotesTransport
    {
        return new class($failFirst) implements HostedQuotesTransport
        {
            public int $attempts = 0;

            /** @var list<array{operation: string, parameters: array<string, string>}> */
            public array $calls = [];

            public function __construct(private bool $failFirst) {}

            public function call(string $operation, array $parameters): string
            {
                $this->attempts++;
                $this->calls[] = ['operation' => $operation, 'parameters' => $parameters];

                if ($this->failFirst && $this->attempts === 1) {
                    throw new HostedQuotesException('soap_fault', 'The Hosted eQuotes service returned a SOAP fault.', null, true);
                }

                return (string) file_get_contents(base_path('tests/Fixtures/HostedQuotes/motor-list-names.xml'));
            }
        };
    }

    public function test_vehicle_model_lookup_is_one_uat_call_and_does_not_rate(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $transport = new class implements HostedQuotesTransport
        {
            /** @var list<array{operation: string, parameters: array<string, string>}> */
            public array $calls = [];

            public function call(string $operation, array $parameters): string
            {
                $this->calls[] = ['operation' => $operation, 'parameters' => $parameters];

                return '<Response><Models><Model Name="A 250 AMG LINE E AUTO"/><Model Name="A 180"/></Models></Response>';
            }
        };
        $this->app->instance(HostedQuotesTransport::class, $transport);
        $settings = app(HostedQuotesSettings::class);
        $permit = app(HostedQuotesSingleUsePermit::class);

        try {
            app(HostedQuotesClient::class)->getVehicleModels($allSport, 'MC');
            $this->fail('An unauthorised vehicle lookup was sent.');
        } catch (HostedQuotesException) {
            $this->assertSame([], $transport->calls);
        }

        $permit->grantVehicleModels($settings, 'MC');
        $result = app(HostedQuotesClient::class)->getVehicleModels($allSport, 'MC');

        $this->assertCount(1, $transport->calls);
        $this->assertSame('getVehicleModels', $transport->calls[0]['operation']);
        $request = $transport->calls[0]['parameters']['requestXML'];
        $this->assertStringContainsString('<Product>Motor</Product>', $request);
        $this->assertStringContainsString('<Make>MC</Make>', $request);
        $this->assertStringContainsString('<Country>UK</Country>', $request);
        $this->assertStringNotContainsString('<Model>', $request);
        $this->assertStringNotContainsString('<BrokerReference>', $request);
        $this->assertStringNotContainsString('<Brand', $request);
        $this->assertSame('A 250 AMG LINE E AUTO', $result['parsed']['models'][0]['name']);
        $this->assertSame([], $result['parsed']['abi_codes']);

        try {
            app(HostedQuotesClient::class)->getVehicleModels($allSport, 'MC');
            $this->fail('A second vehicle lookup was sent.');
        } catch (HostedQuotesException) {
            $this->assertCount(1, $transport->calls);
        }
    }

    public function test_vehicle_specs_stay_unsent_until_their_own_grant_and_errors_store_no_abi(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $got2Insure = Brand::query()->where('code', 'G2I')->firstOrFail();
        $transport = new class implements HostedQuotesTransport
        {
            /** @var list<array{operation: string, parameters: array<string, string>}> */
            public array $calls = [];

            public string $response = '<Response><Make Name="MC"/><Models/></Response>';

            public function call(string $operation, array $parameters): string
            {
                $this->calls[] = ['operation' => $operation, 'parameters' => $parameters];

                return $this->response;
            }
        };
        $this->app->instance(HostedQuotesTransport::class, $transport);
        config(['integrations.providers.hosted_quotes.brands.G2I.requestor_id' => 'REQ-G2I']);
        $settings = app(HostedQuotesSettings::class);
        $permit = app(HostedQuotesSingleUsePermit::class);

        try {
            app(HostedQuotesClient::class)->getVehicleSpecs($allSport, 'MC', 'A 250 AMG LINE E AUTO');
            $this->fail('An unauthorised specification lookup was sent.');
        } catch (HostedQuotesException) {
            $this->assertSame([], $transport->calls);
        }

        $permit->grantVehicleModels($settings, 'MC');

        try {
            app(HostedQuotesClient::class)->getVehicleSpecs($allSport, 'MC', 'A 250 AMG LINE E AUTO');
            $this->fail('A model grant sent a specification lookup.');
        } catch (HostedQuotesException) {
            $this->assertSame([], $transport->calls);
        }

        $permit->revoke();
        $permit->grantVehicleSpecs($settings, 'MC', 'A 250 AMG LINE E AUTO');

        try {
            app(HostedQuotesClient::class)->getVehicleSpecs($got2Insure, 'MC', 'A 250 AMG LINE E AUTO');
            $this->fail('A separate account sent a specification lookup.');
        } catch (HostedQuotesException) {
            $this->assertSame([], $transport->calls);
        }

        $empty = app(HostedQuotesClient::class)->getVehicleSpecs($allSport, 'MC', 'A 250 AMG LINE E AUTO');
        $this->assertSame('ok', $empty['parsed']['result']);
        $this->assertSame([], $empty['parsed']['models']);
        $this->assertSame([], $empty['parsed']['abi_codes']);
        $this->assertCount(1, $transport->calls);
        $this->assertStringContainsString('<Model>A 250 AMG LINE E AUTO</Model>', $transport->calls[0]['parameters']['requestXML']);

        $transport->response = '<Response><Error><Id>3011</Id><Message>Quote failure</Message><Details>Failed Quote: Invalid car code.</Details></Error></Response>';
        $permit->grantVehicleSpecs($settings, 'MC', 'A 180');
        $error = app(HostedQuotesClient::class)->getVehicleSpecs($allSport, 'MC', 'A 180');

        $this->assertSame('provider_validation', $error['parsed']['result']);
        $this->assertSame('3011', $error['parsed']['provider_code']);
        $this->assertSame([], $error['parsed']['abi_codes']);
        $this->assertSame('provider_error', IntegrationAuditEvent::query()->where('operation', 'getVehicleSpecs')->latest('id')->value('status'));
        $this->assertCount(2, $transport->calls);
    }

    public function test_vehicle_specifications_keep_the_provider_fields_and_do_not_choose_a_code(): void
    {
        $parsed = app(HostedQuotesVehicleResponse::class)->parse(<<<'XML'
<Response>
  <Make Name="MERCEDES-BENZ">
    <Model Name="A250E">
      <Specs>
        <Spec Identifier="29803026">
          <Type>AMG LINE</Type>
          <EngineCapacity>1332</EngineCapacity>
          <YearProductionStarts>2019</YearProductionStarts>
          <YearProductionEnd>2025</YearProductionEnd>
          <AbiCode>32133641</AbiCode>
          <CarPlanDefinition>
            <Doors>4</Doors>
            <BodyType>Saloon</BodyType>
            <FuelType>Petrol</FuelType>
            <TransmissionType>Automatic</TransmissionType>
          </CarPlanDefinition>
        </Spec>
        <Spec Identifier="29803025">
          <Type>AMG LINE</Type>
          <EngineCapacity>1332</EngineCapacity>
          <YearProductionStarts>2019</YearProductionStarts>
          <YearProductionEnd>2025</YearProductionEnd>
          <AbiCode>32133640</AbiCode>
          <CarPlanDefinition>
            <Doors>5</Doors>
            <BodyType>Hatchback</BodyType>
            <FuelType>Petrol</FuelType>
            <TransmissionType>Automatic</TransmissionType>
          </CarPlanDefinition>
        </Spec>
      </Specs>
    </Model>
  </Make>
</Response>
XML);

        $this->assertSame('ok', $parsed['result']);
        $this->assertSame('A250E', $parsed['models'][0]['name']);
        $this->assertNull($parsed['models'][0]['text']);
        $this->assertSame(['32133641', '32133640'], $parsed['abi_codes']);
        $this->assertSame('Saloon', $parsed['specifications'][0]['body_type']);
        $this->assertSame('Hatchback', $parsed['specifications'][1]['body_type']);
        $this->assertSame('1332', $parsed['specifications'][0]['engine_capacity']);
        $this->assertSame('Petrol', $parsed['specifications'][0]['fuel_type']);
        $this->assertSame('Automatic', $parsed['specifications'][0]['transmission_type']);
    }

    public function test_a_local_parking_answer_is_reviewed_and_is_not_rewritten(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        app(HostedQuotesEnumerationService::class)->replaceValues($riviera, 'Motor', 'field:Vehicle/NightLocation', 'Vehicle/NightLocation', [
            ['abi_code' => '4', 'abi_description' => 'Parked On Drive', 'vt' => '3', 'vt_code' => 'd', 'vt_description' => 'Parked on Drive'],
            ['abi_code' => '1', 'abi_description' => 'Garage', 'vt' => '1', 'vt_code' => 'G', 'vt_description' => 'Garaged'],
            ['abi_code' => '5', 'abi_description' => 'Car Park', 'vt' => '6', 'vt_code' => 'CP', 'vt_description' => 'Car Park'],
        ], ['source' => 'field'], 'provider');
        app(HostedQuotesEnumerationService::class)->replaceValues($riviera, 'Motor', 'field:Person/LicType', 'Person/LicType', [
            ['abi_code' => 'F', 'abi_description' => 'Full (UK)', 'vt' => '2', 'vt_code' => 'F', 'vt_description' => 'Full'],
        ], ['source' => 'field'], 'provider');

        $rows = collect(app(MotorAnswerReview::class)->rows($riviera));
        $driveway = $rows->first(fn (array $row): bool => $row['stored'] === 'overnight_parking' && $row['eolas'] === 'Driveway');
        $full = $rows->first(fn (array $row): bool => $row['stored'] === 'licence_type' && $row['eolas'] === 'Full');
        $carPark = $rows->first(fn (array $row): bool => $row['stored'] === 'overnight_parking' && $row['eolas'] === 'Car park');

        $this->assertSame('Proposed', $driveway['equivalent']);
        $this->assertSame('No', $driveway['verified']);
        $this->assertSame('Yes', $driveway['confirmation']);
        $this->assertSame('4', $driveway['abi_code']);
        $this->assertSame('Yes', $full['equivalent']);
        $this->assertSame('Yes', $full['verified']);
        $this->assertSame('Existing answers only', $full['confirmation']);
        $this->assertSame('F', $full['abi_code']);
        $this->assertSame('Proposed', $carPark['equivalent']);
        $this->assertSame('No', $carPark['verified']);
        $this->assertSame('5', $carPark['abi_code']);

        $lists = app(MotorListOptions::class);
        $this->assertArrayNotHasKey('overnight_parking', $lists->selections($riviera, ['overnight_parking' => 'driveway']));
        $this->assertSame('driveway', $lists->keepStored($riviera, ['overnight_parking' => 'driveway'], ['overnight_parking' => ''])['overnight_parking']);
        $this->assertSame('F', $lists->selections($riviera, ['licence_type' => 'F'])['licence_type']['abi_code']);
    }

    public function test_the_motor_rating_screen_stays_closed_and_a_single_use_quote_is_not_sent_until_granted(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $administrator = $this->staff('super-administrator', $riviera);
        $transport = new class implements HostedQuotesTransport
        {
            /** @var list<array{operation: string, parameters: array<string, string>}> */
            public array $calls = [];

            public string $response = '<Response></Response>';

            public function call(string $operation, array $parameters): string
            {
                $this->calls[] = ['operation' => $operation, 'parameters' => $parameters];

                return $this->response;
            }
        };
        $this->app->instance(HostedQuotesTransport::class, $transport);
        $xsd = resource_path('schemas/open-gi/HostedQuoteRiskMotor.xsd');

        if (is_file($xsd)) {
            config(['integrations.providers.hosted_quotes.motor_xsd' => $xsd]);
        }

        $page = $this->actingAs($administrator)
            ->get(route('integrations.hosted-quotes'))
            ->assertOk()
            ->assertSee('Not ready for authorised UAT getQuote')
            ->assertSee('Motor rating activation')
            ->assertSee('Diagnostic UAT')
            ->assertDontSee('REQ-RIV')
            ->assertDontSee('HBR-REF');

        if (is_file($xsd)) {
            $page->assertSee('Ready for offline validation');
        }

        config(['integrations.providers.hosted_quotes.external_calls_authorised' => true]);

        $this->assertSame([], $transport->calls);

        $request = app(HostedQuotesRequestXml::class)->motorQuote('REQ-RIV', 'OGI001', 'QTE-RIV-FICTIONAL');
        $risk = '<Risk><Vehicle><Registration>SECRETREG</Registration></Vehicle></Risk>';

        try {
            app(HostedQuotesClient::class)->getMotorQuote($riviera, $request, $risk);
            $this->fail('A Motor quotation was sent without the single-use permit.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('quote_not_authorised', $exception->classification);
        }

        $this->assertSame([], $transport->calls);

        config(['integrations.providers.hosted_quotes.external_calls_authorised' => false]);
        $permit = app(HostedQuotesMotorQuotePermit::class);

        try {
            $permit->grant(app(HostedQuotesSettings::class));
            $this->fail('A Motor quotation was armed without a Private Car SelectList.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('select_list_unverified', $exception->classification);
        }

        $this->assertSame([], $transport->calls);

        $package = app(MotorUatQuotePackage::class)->prepare($riviera);
        $this->assertFalse($package['submitted']);
        $this->assertFalse($package['approved']);
        $this->assertFalse($package['ready_for_submission']);
        $this->assertNull($package['select_list']);
        $this->assertSame('99', $package['quote_id']);
        $this->assertNull($package['request_xml']);

        config(['integrations.providers.hosted_quotes.accounts.riviera_group.select_list' => '7']);
        $permit->grant(app(HostedQuotesSettings::class));
        $authorised = app(HostedQuotesRequestXml::class)->motorQuote('REQ-RIV', 'OGI001', '99', '7');
        $transport->response = '<Response><QuoteRequest ChargeBasis="P" Id="99" brokerRef="OGI001"><Quotes ref="OQT-1"><Quote seq="1"><Premium>369.54</Premium><VolXS>100</VolXS><TotalXS>200</TotalXS><IPT>44.34</IPT><InsurerName>Example Insurer</InsurerName></Quote></Quotes></QuoteRequest></Response>';

        try {
            app(HostedQuotesClient::class)->getMotorQuote($riviera, $request, $risk);
            $this->fail('A Motor quotation without SelectList was sent.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('quote_not_authorised', $exception->classification);
        }

        try {
            app(HostedQuotesClient::class)->getMotorQuote($riviera, app(HostedQuotesRequestXml::class)->motorQuote('REQ-RIV', 'OGI001', '99', '1'), $risk);
            $this->fail('SelectList 1 was sent while Private Car list 7 was configured.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('quote_not_authorised', $exception->classification);
        }

        $this->assertSame([], $transport->calls);

        $sent = app(HostedQuotesClient::class)->getMotorQuote($riviera, $authorised, $risk);

        $this->assertCount(1, $transport->calls);
        $this->assertSame('getQuote', $transport->calls[0]['operation']);
        $this->assertSame('369.54', $sent['parsed']['outcomes'][0]['display_premium']);
        $this->assertSame('44.34', $sent['parsed']['outcomes'][0]['ipt']);
        $this->assertSame('quoted', $sent['parsed']['result']);
        $this->assertStringContainsString('<SelectList>7</SelectList>', $transport->calls[0]['parameters']['requestXML']);
        $this->assertStringNotContainsString('SECRETREG', (string) json_encode(IntegrationAuditEvent::query()->get()->toArray()));
        $this->assertStringNotContainsString('REQ-RIV', (string) json_encode(IntegrationAuditEvent::query()->get()->toArray()));

        try {
            app(HostedQuotesClient::class)->getMotorQuote($riviera, $request, $risk);
            $this->fail('The single-use quotation was sent twice.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('quote_not_authorised', $exception->classification);
        }

        $permit->grant(app(HostedQuotesSettings::class));

        try {
            app(HostedQuotesClient::class)->getMotorQuote($allSport, $request, $risk);
            $this->fail('All Sport used the Riviera quotation permit.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('quote_not_authorised', $exception->classification);
        }

        $this->assertCount(1, $transport->calls);
    }

    public function test_the_default_panel_uat_omits_select_list_and_is_not_a_production_fallback(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $got2 = Brand::query()->where('code', 'G2I')->firstOrFail();
        config([
            'integrations.providers.hosted_quotes.accounts.riviera_group.requestor_id' => 'REQ-RIV',
            'integrations.providers.hosted_quotes.accounts.riviera_group.broker_reference' => 'OGI001',
            'integrations.providers.hosted_quotes.accounts.riviera_group.select_list' => '',
            'integrations.providers.hosted_quotes.external_calls_authorised' => false,
            'integrations.providers.hosted_quotes.enumeration_retrieval_authorised' => false,
        ]);
        $package = app(MotorUatQuotePackage::class)->prepareDefaultPanel($allSport);
        $permit = app(HostedQuotesMotorQuotePermit::class);
        $settings = app(HostedQuotesSettings::class);

        $this->assertFalse($package['submitted']);
        $this->assertFalse($package['approved']);
        $this->assertFalse($package['ready_for_submission']);
        $this->assertFalse($package['production']);
        $this->assertTrue($package['one_use']);
        $this->assertNull($package['select_list']);
        $this->assertIsString($package['request_xml']);
        $this->assertStringNotContainsString('<SelectList', $package['request_xml']);
        $this->assertStringNotContainsString('<Brand', $package['request_xml']);
        $this->assertStringContainsString('<BrokerReference>OGI001</BrokerReference>', $package['request_xml']);
        $this->assertSame('Technical UAT on the shared Hosted eQuotes account. Open GI attribution to All Sport is not claimed.', $package['attribution']);

        try {
            $permit->grant($settings);
            $this->fail('The panel grant was armed without a Private Car SelectList.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('select_list_unverified', $exception->classification);
        }

        $permit->grantDefaultPanel($settings);
        $request = $package['request_xml'];
        $risk = '<Risk><Vehicle><Registration>FICT01</Registration></Vehicle></Risk>';
        $this->assertTrue($permit->allows($allSport, 'Motor', $request, $risk));
        $this->assertFalse($permit->allows($allSport, 'Motor', str_replace('</Quote>', '<SelectList>1</SelectList></Quote>', $request), $risk));
        $this->assertFalse($permit->allows($got2, 'Motor', $request, $risk));
        $this->assertFalse($permit->consumed());
    }

    private function staff(string $role, Brand $brand): User
    {
        $user = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach(
            Role::query()->where('slug', $role)->firstOrFail()->id,
            ['brand_scope' => $brand->id],
        );

        return $user;
    }
}
