<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Integrations\HostedQuotes\HostedQuotesClient;
use App\Integrations\HostedQuotes\HostedQuotesException;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Integrations\HostedQuotes\HostedQuotesTransport;
use App\Models\Brand;
use App\Models\HostedQuoteList;
use App\Models\InsurancePolicy;
use App\Models\IntegrationAuditEvent;
use App\Models\MotorQuoteAttempt;
use App\Models\PrivateCarSaleSelection;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Motor\MotorQuotePreparation;
use App\Services\Motor\OpenGiVehicleDiscovery;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\VehicleCatalogue;
use Tests\TestCase;

class MotorDiagnosticQuoteTest extends TestCase
{
    use RefreshDatabase;

    private HostedQuotesTransport $transport;

    private bool $motorSchemaAvailable = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
            InsuranceCatalogueSeeder::class,
        ]);

        config([
            'app.env' => 'testing',
            'integrations.providers.hosted_quotes.uat_diagnostic_rating' => true,
            'integrations.providers.hosted_quotes.external_calls_authorised' => false,
            'integrations.providers.hosted_quotes.enumeration_retrieval_authorised' => false,
            'integrations.providers.hosted_quotes.accounts.riviera_group.requestor_id' => 'REQ-RIV',
            'integrations.providers.hosted_quotes.accounts.riviera_group.broker_reference' => 'OGI001',
            'integrations.providers.hosted_quotes.accounts.riviera_group.select_list' => '',
            'integrations.providers.hosted_quotes.environment' => 'uat',
            'integrations.providers.hosted_quotes.motor_xsd' => resource_path('schemas/open-gi/HostedQuoteRiskMotor.xsd'),
            'integrations.private_car.all_sport.rating_provider' => 'open_gi',
            'integrations.private_car.all_sport.vehicle_provider' => 'open_gi',
            'integrations.private_car.brands.HBR.rating_provider' => 'open_gi',
            'integrations.private_car.brands.HBR.vehicle_provider' => 'open_gi',
            'integrations.private_car.brands.HBR.rating_enabled' => true,
        ]);

        $this->motorSchemaAvailable = is_file(resource_path('schemas/open-gi/HostedQuoteRiskMotor.xsd'));

        $this->transport = new class implements HostedQuotesTransport
        {
            /** @var list<array{operation: string, parameters: array<string, string>}> */
            public array $calls = [];

            public string $response = '';

            /** @var list<string> */
            public array $queue = [];

            public function call(string $operation, array $parameters): string
            {
                $this->calls[] = ['operation' => $operation, 'parameters' => $parameters];
                $response = $this->queue === [] ? $this->response : array_shift($this->queue);

                if ($response === 'fault') {
                    throw new HostedQuotesException('soap_fault', 'The Hosted eQuotes service returned a SOAP fault.');
                }

                return $response;
            }
        };
        $this->app->instance(HostedQuotesTransport::class, $this->transport);
        VehicleCatalogue::store();
    }

    public function test_an_authorised_administrator_can_rate_a_complete_risk_without_a_separate_permit(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $admin = $this->staff('super-administrator', $allSport);
        $quotation = $this->readyQuotation($admin, $allSport);

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertDontSee('data-wait="Requesting insurer prices"', false);
        $this->actingAs($agent)->post(route('quotations.agent.motor-quote', $quotation))->assertForbidden();
        $this->actingAs($agent)->post(route('quotations.agent.motor-synthetic', $quotation))->assertForbidden();
        $this->actingAs($agent)->post(route('quotations.agent.vehicle-models', $quotation))->assertForbidden();
        $this->assertSame([], $this->transport->calls);

        if (! $this->motorSchemaAvailable) {
            $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
                ->assertOk()
                ->assertSee('The Motor XSD is not available, so this risk was not validated.')
                ->assertSee('type="button" disabled>Get insurer quotes', false)
                ->assertDontSee('data-wait="Requesting insurer prices"', false);
            $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))->assertRedirect();
            $this->assertSame([], $this->transport->calls);

            return;
        }

        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('data-wait="Requesting insurer prices"', false)
            ->assertSee('Get Quote is available')
            ->assertSee('SelectList is omitted')
            ->assertDontSee('Authorise one diagnostic request')
            ->assertDontSee('Mark as wholly synthetic')
            ->assertDontSee('not marked wholly synthetic')
            ->assertDontSee('type="button" disabled>Get insurer quotes', false);
        $this->assertNotSame(true, $quotation->latestVersion?->proposal_data['diagnostic_synthetic'] ?? null);

        $this->transport->response = $this->pricedResponse('OQT-99', '369.54');
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))
            ->assertRedirect(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']));

        $this->assertCount(1, $this->transport->calls);
        $this->assertSame('getQuote', $this->transport->calls[0]['operation']);
        $request = $this->transport->calls[0]['parameters']['requestXML'];
        $this->assertStringContainsString('Id="99"', $request);
        $this->assertStringContainsString('<BrokerReference>OGI001</BrokerReference>', $request);
        $this->assertStringNotContainsString('<SelectList', $request);
        $this->assertStringNotContainsString('<Branch', $request);
        $this->assertStringNotContainsString('<Brand', $request);
        $audit = IntegrationAuditEvent::query()->where('operation', 'getQuote')->latest('id')->first();
        $this->assertSame('uat', $audit?->request_meta['rating_environment'] ?? null);
        $this->assertSame('openquote.openecommerce.co.uk', $audit?->request_meta['endpoint_host'] ?? null);
        $this->assertFalse($audit?->request_meta['branch_transmitted'] ?? true);
        $this->assertArrayNotHasKey('requestor_id', $audit?->request_meta ?? []);
        $this->assertStringNotContainsString('sendToBroker', $request);
        $riskXml = $this->transport->calls[0]['parameters']['riskXML'];
        $this->assertStringContainsString('<ABICode>32133641</ABICode>', $riskXml);
        $this->assertStringContainsString('<Doors>4</Doors>', $riskXml);
        $this->assertStringContainsString('<Type>AMG LINE</Type>', $riskXml);
        $this->assertStringNotContainsString('<Transmission', $riskXml);
        $this->assertStringNotContainsString('Private Hire', $riskXml);

        $quotation->refresh();
        $options = $quotation->latestVersion?->options()->orderBy('created_at')->get();
        $this->assertCount(2, $options);
        $this->assertSame('quoted', $options[0]->outcome->value);
        $this->assertSame('369.54', $options[0]->gross_premium);
        $this->assertSame('declined', $options[1]->outcome->value);
        $this->assertSame('BASE RATE', $options[1]->reason_text);
        $this->assertSame(1, MotorQuoteAttempt::query()->count());
        $attempt = MotorQuoteAttempt::query()->first();
        $this->assertSame($riskXml, $attempt?->risk_xml);
        $this->assertSame($request, $attempt?->request_xml);
        $this->assertStringContainsString('OQT-99', (string) $attempt?->response_xml);
        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']))
            ->assertOk()
            ->assertSee('Administrator diagnostics — Open GI request &amp; response', false)
            ->assertSee('This is the risk XML captured before transmission.');
        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']))
            ->assertOk()
            ->assertDontSee('Administrator diagnostics — Open GI request', false);
        $this->actingAs($agent)->get(route('quotations.agent.open-gi-diagnostic', ['quotation' => $quotation, 'attempt' => $attempt]))
            ->assertForbidden();
        $this->actingAs($admin)->get(route('quotations.agent.open-gi-diagnostic', ['quotation' => $quotation, 'attempt' => $attempt, 'redacted' => 1]))
            ->assertOk()
            ->assertDontSee('OGI001');
        $this->assertSame(0, InsurancePolicy::query()->count());
        $this->assertSame(0, PrivateCarSaleSelection::query()->count());

        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']))
            ->assertOk()
            ->assertSee('Example Insurer')
            ->assertSee('BASE RATE')
            ->assertSee('Rating attempt 1')
            ->assertSee('not for sale')
            ->assertSee('£369.54')
            ->assertDontSee(route('quotations.market.sale', $quotation), false);

        $this->actingAs($admin)
            ->from(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']))
            ->post(route('quotations.market.sale', $quotation), [
                'insurer_name' => 'Example Insurer',
                'source' => 'open_gi',
                'stage' => 'selected',
                'insurer_premium' => '369.54',
            ])
            ->assertSessionHasErrors('source');
        $this->assertSame(0, PrivateCarSaleSelection::query()->count());
        $this->assertSame('https://openquote.openecommerce.co.uk/OpenQuote/HostedQuotes', app(HostedQuotesSettings::class)->endpoint());

        config(['integrations.providers.hosted_quotes.environment' => 'live']);
        $settings = app(HostedQuotesSettings::class);
        $this->assertSame('live', $settings->environment());
        $this->assertSame('https://openquote.co.uk/OpenQuote/HostedQuotes?wsdl', $settings->wsdl());
        $this->assertSame('https://openquote.co.uk/OpenQuote/HostedQuotes', $settings->endpoint());
        $this->assertSame('1', $settings->privateCarSelectList());
        $this->assertTrue($settings->addressesMatch());
        $this->assertFalse($settings->liveQuoteSubmissionAuthorised());
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', 'Title uses uQRTL on Person/Title. The Live list is not stored, so a Live quotation is not sent. No request was sent.');
        $this->assertCount(1, $this->transport->calls);
    }

    public function test_a_live_endpoint_does_not_reuse_the_uat_broker_identity(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        config(['integrations.providers.hosted_quotes.environment' => 'live']);

        try {
            app(HostedQuotesClient::class)->getMotorQuote($allSport, '<QuoteRequest/>', '<Risk/>');
            $this->fail('The live endpoint accepted the UAT broker identity.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('live_not_authorised', $exception->classification);
        }

        $this->assertCount(0, $this->transport->calls);
        $audit = IntegrationAuditEvent::query()->where('operation', 'getQuote')->latest('id')->first();
        $this->assertSame('live', $audit?->request_meta['rating_environment'] ?? null);
        $this->assertSame('openquote.co.uk', $audit?->request_meta['endpoint_host'] ?? null);
        $this->assertFalse($audit?->request_meta['branch_transmitted'] ?? true);
        $encoded = json_encode($audit?->request_meta) ?: '';
        $this->assertStringNotContainsString('REQ-RIV', $encoded);
        $this->assertStringNotContainsString('OGI001', $encoded);
    }

    public function test_an_earlier_open_gi_confirmation_rates_without_a_synthetic_marker_or_new_provenance_keys(): void
    {
        $this->requireMotorSchema();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $admin = $this->staff('super-administrator', $allSport);
        $quotation = $this->readyQuotation($admin, $allSport);
        $proposal = $quotation->latestVersion?->proposal_data;
        unset($proposal['open_gi_vehicle']['provider'], $proposal['open_gi_vehicle']['operation'], $proposal['diagnostic_synthetic']);
        $quotation->latestVersion?->update(['proposal_data' => $proposal]);

        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('data-wait="Requesting insurer prices"', false)
            ->assertSee('>Get insurer quotes<', false)
            ->assertDontSee('Mark as wholly synthetic');
        $prepared = app(MotorQuotePreparation::class)->prepare($quotation->fresh());
        $this->assertStringContainsString('<ABICode>32133641</ABICode>', $prepared['xml']);

        $proposal['open_gi_vehicle']['provider'] = 'nvt';
        $quotation->latestVersion?->update(['proposal_data' => $proposal]);
        $rejected = app(MotorQuotePreparation::class)->prepare($quotation->fresh());
        $this->assertStringNotContainsString('<ABICode>', $rejected['xml']);
    }

    public function test_a_rated_version_can_be_rated_again_without_replacing_the_first_response(): void
    {
        $this->requireMotorSchema();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $admin = $this->staff('super-administrator', $allSport);
        $quotation = $this->readyQuotation($admin, $allSport);
        $this->transport->response = $this->pricedResponse('OQT-1', '369.54');
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))->assertRedirect();

        $this->actingAs($admin)->put(route('quotations.agent.update', $quotation), [
            'section' => 'cover',
            'intent' => 'save',
            'risk' => [
                'voluntary_excess' => '100',
                'inception_date' => '2026-12-01',
            ],
        ])->assertRedirect();
        $this->assertCount(1, $this->transport->calls);

        $this->transport->response = $this->pricedResponse('OQT-2', '410.00');
        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('data-wait="Requesting insurer prices"', false);
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))->assertRedirect();

        $this->assertCount(2, $this->transport->calls);
        $quotation->refresh();
        $premiums = $quotation->latestVersion?->options()->orderBy('id')->pluck('gross_premium')->all();
        $this->assertSame(['369.54', null, '410.00', null], $premiums);
        $this->assertSame([1, 2], MotorQuoteAttempt::query()->orderBy('attempt_number')->pluck('attempt_number')->all());

        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']))
            ->assertOk()
            ->assertSee('Rating attempt 1')
            ->assertSee('Rating attempt 2')
            ->assertSee('£369.54')
            ->assertSee('£410.00');
    }

    public function test_an_in_progress_request_and_the_rate_limit_do_not_send_another_call(): void
    {
        $this->requireMotorSchema();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $admin = $this->staff('super-administrator', $allSport);
        $quotation = $this->readyQuotation($admin, $allSport);
        $lock = Cache::lock('motor-diagnostic-quote-'.$quotation->latestVersion?->id, 120);
        $this->assertTrue($lock->get());

        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', 'A rating request is already in progress for this version. No further request was sent.');
        $this->assertSame([], $this->transport->calls);
        $lock->release();

        RateLimiter::for('motor-uat', fn () => Limit::perMinute(1)->by('motor-uat-test'));
        $this->transport->response = $this->pricedResponse('OQT-1', '369.54');
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))->assertRedirect();
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))->assertStatus(429);
        $this->assertCount(1, $this->transport->calls);
    }

    public function test_a_blank_select_list_is_omitted_and_a_configured_list_is_used(): void
    {
        $this->requireMotorSchema();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $admin = $this->staff('super-administrator', $allSport);
        $quotation = $this->readyQuotation($admin, $allSport);
        $this->transport->response = '<Response><QuoteRequest Id="99"><Quotes ref="OQT-99"><Quote seq="1"><InsurerName>Example Insurer</InsurerName><ReferOrRefuse>REFUSE</ReferOrRefuse><ReferOrRefuseReason>BASE RATE</ReferOrRefuseReason></Quote></Quotes></QuoteRequest></Response>';
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))->assertRedirect();
        $this->assertStringNotContainsString('<SelectList', $this->transport->calls[0]['parameters']['requestXML']);

        config(['integrations.providers.hosted_quotes.accounts.riviera_group.select_list' => '7']);
        $configured = $this->readyQuotation($admin, $allSport);
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $configured))->assertRedirect();
        $this->assertStringContainsString('<SelectList>7</SelectList>', $this->transport->calls[1]['parameters']['requestXML']);
        $this->assertStringNotContainsString('<SelectList>1</SelectList>', $this->transport->calls[1]['parameters']['requestXML']);
    }

    public function test_a_provider_fault_is_stored_and_an_unverified_vehicle_is_not_sent(): void
    {
        $this->requireMotorSchema();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $admin = $this->staff('super-administrator', $allSport);
        $quotation = $this->quotation($admin, $allSport);
        $this->risk($quotation);

        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('Choose the vehicle specification on the Vehicle step')
            ->assertSee('confirm_without_abi', false)
            ->assertDontSee('>Get insurer quotes<', false);
        $this->actingAs($admin)->put(route('quotations.agent.update', $quotation), [
            'section' => 'cover',
            'intent' => 'save',
            'risk' => [
                'voluntary_excess' => '250',
                'inception_date' => '2026-12-01',
            ],
        ])->assertRedirect();
        $this->assertSame('250', $quotation->fresh()->latestVersion?->proposal_data['motor_risk']['values']['voluntary_excess'] ?? null);
        $this->assertSame([], $this->transport->calls);

        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', 'No verified vehicle ABI code is stored. Open GI UAT error 3011 rejected a request that omitted Vehicle/ABICode because no car code was entered. The model name is kept and is not copied into that element. The rating request stays blocked. No request was sent.');
        $this->assertSame([], $this->transport->calls);

        $this->actingAs($admin)->post(route('quotations.agent.vehicle-specification', $quotation), [
            'identifier' => '29803026',
        ])->assertRedirect();
        $this->transport->response = 'fault';
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))->assertRedirect();

        $quotation->refresh();
        $option = $quotation->latestVersion?->options()->first();
        $this->assertSame('technical_error', $option?->outcome->value);
        $this->assertSame('failed', MotorQuoteAttempt::query()->value('status'));
        $this->assertStringContainsString('SOAP fault', (string) $option?->reason_text);
        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']))
            ->assertOk()
            ->assertSee('SOAP fault');
    }

    public function test_a_validation_error_keeps_each_attempts_environment_and_formats_the_saved_postcode(): void
    {
        $this->requireMotorSchema();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $admin = $this->staff('super-administrator', $allSport);
        $agent = $this->staff('sales-agent', $allSport);
        $quotation = $this->readyQuotation($admin, $allSport);
        $version = $quotation->latestVersion;
        $proposal = $version?->proposal_data ?? [];
        $proposal['motor_risk']['values']['postcode'] = 'TQ4 6BU';
        $proposal['motor_risk']['values']['overnight_postcode'] = 'tq46ha';
        $version?->update(['proposal_data' => $proposal]);
        $quotation->unsetRelation('latestVersion');

        $this->transport->response = '<Response><QuoteRequest Id="99" brokerRef="OGI001"><Errors><Error><Id>3011</Id><Message>Quote failure</Message><Details>Failed Quote: Postcode is not valid. Reason:Post code invalid</Details></Error></Errors></QuoteRequest></Response>';
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))->assertRedirect();

        $this->assertCount(1, $this->transport->calls);
        $risk = $this->transport->calls[0]['parameters']['riskXML'];
        $this->assertStringContainsString('<PostCode>TQ4 6BU</PostCode>', $risk);
        $this->assertStringContainsString('<OvernightPostCode>TQ4 6HA</OvernightPostCode>', $risk);
        $this->assertStringNotContainsString('tq46ha', $risk);

        $option = $quotation->fresh()->latestVersion?->options()->first();
        $this->assertSame('validation_error', $option?->outcome->value);
        $this->assertSame('3011', $option?->reason_code);
        $this->assertSame('uat', $option?->response_data['environment'] ?? null);
        $this->assertSame('Open GI UAT — Diagnostic Rating', $option?->response_data['label'] ?? null);
        $this->assertSame(app(HostedQuotesSettings::class)->endpoint(), $option?->response_data['endpoint'] ?? null);
        $this->assertSame([
            ['element' => 'Person/PostCode', 'value' => 'TQ4 6BU'],
            ['element' => 'Vehicle/OvernightPostCode', 'value' => 'TQ4 6HA'],
        ], $option?->response_data['submitted_postcodes'] ?? null);

        $quotation->latestVersion?->options()->create([
            'status' => QuoteStatus::Draft,
            'outcome' => InsurerOutcome::ValidationError,
            'provider' => 'hosted_quotes',
            'result_source' => 'production',
            'reason_code' => '3011',
            'reason_text' => 'Historical live rejection',
            'currency' => 'GBP',
            'quoted_at' => now(),
            'response_data' => [
                'diagnostic' => true,
                'label' => 'Open GI Live',
                'environment' => 'live',
                'endpoint' => 'https://openquote.co.uk/OpenQuote/HostedQuotes',
                'attempt_number' => 2,
                'customer_visible' => false,
            ],
        ]);

        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']))
            ->assertOk()
            ->assertSee('Open GI UAT — Diagnostic Rating')
            ->assertSee('Open GI Live')
            ->assertSee('https://openquote.co.uk/OpenQuote/HostedQuotes')
            ->assertSee('Environment: uat')
            ->assertSee('Environment: live')
            ->assertSee('Vehicle/OvernightPostCode: TQ4 6HA')
            ->assertSee('Administrator diagnostics — Open GI request', false)
            ->assertDontSee('Production provider response');

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']))
            ->assertOk()
            ->assertSee('No insurer quotations available')
            ->assertDontSee('Open GI UAT — Diagnostic Rating')
            ->assertDontSee('Open GI Live')
            ->assertDontSee('https://openquote.co.uk/OpenQuote/HostedQuotes')
            ->assertDontSee('Administrator diagnostics — Open GI request', false)
            ->assertDontSee('Vehicle/OvernightPostCode: TQ4 6HA');
    }

    public function test_production_and_a_disabled_flag_do_not_send_a_diagnostic_request(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $admin = $this->staff('super-administrator', $allSport);
        $quotation = $this->readyQuotation($admin, $allSport);

        config(['app.env' => 'production', 'integrations.providers.hosted_quotes.uat_diagnostic_rating' => true]);
        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertDontSee('data-wait="Requesting insurer prices"', false);
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', 'Diagnostic UAT rating is not available in this environment. No request was sent.');
        $this->actingAs($admin)->post(route('quotations.agent.motor-synthetic', $quotation))->assertForbidden();
        $this->actingAs($admin)->post(route('quotations.agent.vehicle-models', $quotation))->assertForbidden();
        $this->actingAs($admin)->put(route('quotations.agent.update', $quotation), [
            'section' => 'vehicle',
            'intent' => 'identify',
            'risk' => [
                'registration' => 'LO70MHN',
                'make' => 'MC',
                'model' => 'A 250 AMG Line E Auto',
            ],
        ])->assertRedirect()
            ->assertSessionHas('status', 'Open GI vehicle identification is closed. The vehicle details can be saved. No request was sent.');

        config(['app.env' => 'testing', 'integrations.providers.hosted_quotes.uat_diagnostic_rating' => false]);
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', 'Diagnostic UAT rating is not available in this environment. No request was sent.');
        $this->assertSame([], $this->transport->calls);
        $this->assertSame(0, InsurancePolicy::query()->count());
    }

    private function requireMotorSchema(): void
    {
        if (! $this->motorSchemaAvailable) {
            $this->markTestSkipped('HostedQuoteRiskMotor.xsd is not mounted, so this rating request cannot pass schema validation.');
        }
    }

    private function readyQuotation(User $user, Brand $brand): Quotation
    {
        $quotation = $this->quotation($user, $brand);
        $this->risk($quotation);
        $this->actingAs($user)->post(route('quotations.agent.vehicle-specification', $quotation), [
            'identifier' => '29803026',
        ])->assertRedirect();

        return $quotation->refresh();
    }

    public function test_a_negative_sporting_profession_does_not_block_and_a_named_profession_stays_material(): void
    {
        $this->requireMotorSchema();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $admin = $this->staff('super-administrator', $allSport);
        $quotation = $this->readyQuotation($admin, $allSport);

        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('data-wait="Requesting insurer prices"', false)
            ->assertDontSee('Sporting profession is');

        $this->sporting($quotation, 'Footballer');
        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('Sporting profession is "Footballer"')
            ->assertSee('does not include it')
            ->assertSee('not a customer-ready offer')
            ->assertSee('Get Quote is available')
            ->assertSee('data-wait="Requesting insurer prices"', false);
        $this->transport->response = $this->pricedResponse('OQT-SPORT', '410.00');
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))->assertRedirect();
        $this->assertCount(1, $this->transport->calls);
        $this->assertStringNotContainsString('Footballer', $this->transport->calls[0]['parameters']['riskXML']);
        $this->assertStringNotContainsString('SportingProfession', $this->transport->calls[0]['parameters']['riskXML']);
        $stored = $quotation->fresh()->latestVersion?->proposal_data['motor_risk']['values'] ?? [];
        $this->assertSame('Footballer', $stored['sporting_profession'] ?? null);
        $this->assertSame('A01', $stored['occupation'] ?? null);

        $this->sporting($quotation, 'N/A');
        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('data-wait="Requesting insurer prices"', false)
            ->assertSee('Get Quote is available');
    }

    public function test_a_missing_abi_can_be_sent_only_after_a_separate_confirmation(): void
    {
        $this->requireMotorSchema();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $admin = $this->staff('super-administrator', $allSport);
        $quotation = $this->quotation($admin, $allSport);
        $this->risk($quotation);

        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('error 3011', false)
            ->assertSee('confirm_without_abi', false)
            ->assertSee('not a valid insurer quote', false)
            ->assertDontSee('>Get insurer quotes<', false);
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))->assertRedirect();
        $this->assertSame([], $this->transport->calls);

        $this->transport->response = '<Response><Error><Id>3011</Id><Message>Quote failure</Message><Details>Failed Quote: Invalid car code. Reason:No car code entered in quote data.</Details></Error></Response>';
        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation), [
            'confirm_without_abi' => '1',
        ])->assertRedirect()
            ->assertSessionHas('status', 'Rating attempt 1 was rejected by Open GI. Quote failure Failed Quote: Invalid car code. Reason:No car code entered in quote data. This is not a valid insurer quote.');

        $this->assertCount(1, $this->transport->calls);
        $this->assertSame('getQuote', $this->transport->calls[0]['operation']);
        $this->assertStringNotContainsString('<ABICode', $this->transport->calls[0]['parameters']['riskXML']);
        $option = $quotation->fresh()->latestVersion?->options()->first();
        $this->assertSame('3011', $option?->reason_code);
        $this->assertTrue($option?->response_data['omitted_abi'] ?? false);
        $this->assertFalse($option?->response_data['valid_quote'] ?? true);
        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']))
            ->assertOk()
            ->assertSee('Invalid car code')
            ->assertSee('not a valid insurer quote');
    }

    public function test_vehicle_identification_retrieves_one_catalogue_page_for_the_mapped_manufacturer(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $admin = $this->staff('super-administrator', $allSport);
        $settings = app(HostedQuotesSettings::class);
        $list = HostedQuoteList::query()->create([
            'brand_id' => $riviera->id,
            'environment' => 'uat',
            'ogi_product' => 'Motor',
            'country' => 'UK',
            'requestor_fingerprint' => $settings->fingerprint($allSport),
            'list_name' => 'UQR26',
            'checksum' => 'manufacturers',
            'fetch_status' => 'success',
            'source' => 'provider',
            'last_success_at' => now(),
        ]);
        foreach (['MC' => 'MERCEDES-BENZ', 'FD' => 'FORD'] as $code => $description) {
            $list->values()->create([
                'vt' => $code,
                'vt_code' => $code,
                'vt_description' => $description,
                'abi_code' => '',
                'status' => 'active',
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);
        }

        $mercedes = $this->quotation($admin, $allSport);
        $this->risk($mercedes);
        $proposal = $mercedes->latestVersion?->proposal_data;
        $proposal['motor_risk']['values']['make'] = 'Mercedes';
        $proposal['motor_risk']['values']['vehicle_lookup_snapshot'] = json_encode([
            'make' => 'Mercedes',
            'model' => 'A 250 AMG Line E Auto',
            'year' => '2020',
            'engine_size' => '1332',
            'fuel' => 'Petrol',
            'transmission' => 'Automatic',
        ]);
        $proposal['motor_risk']['selections']['make'] = [
            'code' => 'MC',
            'label' => 'MC',
            'vt_code' => 'MC',
            'vt_description' => '',
        ];
        $mercedes->latestVersion?->update(['proposal_data' => $proposal]);
        $this->assertSame('MERCEDES-BENZ', app(OpenGiVehicleDiscovery::class)->present($mercedes->fresh(), $admin)['make']);

        $quotation = $this->quotation($admin, $allSport);
        $this->risk($quotation);
        $proposal = $quotation->latestVersion?->proposal_data;
        $proposal['motor_risk']['values']['make'] = 'FD';
        $proposal['motor_risk']['values']['model'] = 'Focus Zetec';
        $proposal['motor_risk']['values']['engine_size'] = '999';
        $proposal['motor_risk']['values']['vehicle_lookup_snapshot'] = json_encode([
            'make' => 'Ford',
            'model' => 'Focus Zetec',
            'year' => '2020',
            'engine_size' => '999',
            'fuel' => 'Petrol',
            'transmission' => 'Automatic',
        ]);
        $proposal['motor_risk']['selections']['make'] = [
            'code' => 'FD',
            'label' => 'FORD',
            'vt_code' => 'FD',
            'vt_description' => 'FORD',
        ];
        $quotation->latestVersion?->update(['proposal_data' => $proposal]);
        $quotation->unsetRelation('latestVersion');

        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'vehicle']))
            ->assertOk()
            ->assertSee('Retrieve model families')
            ->assertSee('FORD')
            ->assertDontSee('Retrieve Open GI model families for MERCEDES-BENZ');

        $this->transport->response = '<Response><Make Name="FORD"><Model Name="FOCUS"/><Model Name="FIESTA"/></Make></Response>';
        $this->actingAs($admin)->post(route('quotations.agent.vehicle-models', $quotation))->assertRedirect();
        $this->actingAs($admin)->post(route('quotations.agent.vehicle-models', $quotation))->assertRedirect();
        $this->assertCount(1, $this->transport->calls);
        $this->assertSame('getVehicleModels', $this->transport->calls[0]['operation']);
        $this->assertStringContainsString('<Make>FORD</Make>', $this->transport->calls[0]['parameters']['requestXML']);

        $this->transport->response = <<<'XML'
<Response><Make Name="FORD"><Model Name="FOCUS"><Specs><Spec Identifier="55500001"><Type>ZETEC</Type><EngineCapacity>999</EngineCapacity><YearProductionStarts>2018</YearProductionStarts><YearProductionEnd>2024</YearProductionEnd><AbiCode>11112222</AbiCode><CarPlanDefinition><Doors>5</Doors><BodyType>Hatchback</BodyType><FuelType>Petrol</FuelType><TransmissionType>Automatic</TransmissionType></CarPlanDefinition></Spec></Specs></Model></Make></Response>
XML;
        $this->actingAs($admin)->post(route('quotations.agent.vehicle-specs', $quotation), [
            'model' => 'FOCUS',
        ])->assertRedirect();
        $this->actingAs($admin)->post(route('quotations.agent.vehicle-specs', $quotation), [
            'model' => 'FOCUS',
        ])->assertRedirect();
        $this->assertCount(2, $this->transport->calls);
        $this->assertSame('getVehicleSpecs', $this->transport->calls[1]['operation']);
        $this->assertStringContainsString('<Model>FOCUS</Model>', $this->transport->calls[1]['parameters']['requestXML']);

        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'vehicle']))
            ->assertOk()
            ->assertSee('ABI 11112222')
            ->assertSee('Confirm this specification');
        $this->actingAs($admin)->post(route('quotations.agent.vehicle-specification', $quotation), [
            'identifier' => '55500001',
        ])->assertRedirect();
        $this->assertSame('11112222', $quotation->fresh()->latestVersion?->proposal_data['open_gi_vehicle']['abi_code'] ?? null);
        $this->assertCount(2, $this->transport->calls);
    }

    public function test_private_car_identification_uses_open_gi_and_taxi_keeps_nvt(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $admin = $this->staff('super-administrator', $allSport);
        $agent = $this->staff('sales-agent', $allSport);
        $quotation = $this->quotation($admin, $allSport);
        $this->risk($quotation);

        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'vehicle']))
            ->assertOk()
            ->assertDontSee('/quote/taxi/vehicle-lookup', false)
            ->assertSee('/private-car-vehicle', false)
            ->assertSee('Search uses NVT for the registration details')
            ->assertSee('Search registration')
            ->assertSee('Identify with Open GI');
        $this->postJson(route('quote.private-car.vehicle'), ['registration' => 'AB12CDE'])
            ->assertOk()
            ->assertJsonPath('called', false)
            ->assertJsonPath('nvt', false)
            ->assertJsonPath('vehicle', null);
        $this->postJson(route('quote.taxi.vehicle'), ['registration' => 'TX12 ABC'])
            ->assertOk()
            ->assertJsonPath('called', false)
            ->assertJsonFragment(['message' => 'Vehicle lookup is switched off, so no vehicle record was retrieved. Enter the details yourself.']);
        $this->assertSame([], $this->transport->calls);

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'vehicle',
            'intent' => 'identify',
            'journey' => 'guided',
            'risk' => [
                'registration' => 'LO70MHN',
                'make' => 'MC',
                'model' => 'A 250 AMG Line E Auto',
                'year' => '2020',
                'engine_size' => '1332',
            ],
        ])->assertRedirect()
            ->assertSessionHas('status', 'One Open GI specification matched this vehicle. ABI 32133641 is saved on this version. No rating request was sent.');
        $this->assertSame([], $this->transport->calls);
        $this->assertSame('32133641', $quotation->fresh()->latestVersion?->proposal_data['open_gi_vehicle']['abi_code'] ?? null);
        $this->assertSame('29803026', $quotation->fresh()->latestVersion?->proposal_data['open_gi_vehicle']['identifier'] ?? null);

        $proposal = $quotation->fresh()->latestVersion?->proposal_data;
        $proposal['motor_risk']['values']['make'] = 'FD';
        $proposal['motor_risk']['values']['model'] = 'Focus Zetec';
        $proposal['motor_risk']['values']['engine_size'] = '999';
        $proposal['motor_risk']['values']['year'] = '2020';
        $proposal['motor_risk']['values']['vehicle_lookup_snapshot'] = json_encode([
            'make' => 'Ford',
            'model' => 'Focus Zetec',
            'year' => '2020',
            'engine_size' => '999',
            'fuel' => 'Petrol',
            'transmission' => 'Manual',
        ]);
        $proposal['motor_risk']['selections']['make'] = [
            'code' => 'FD',
            'label' => 'FORD',
            'vt_code' => 'FD',
            'vt_description' => 'FORD',
        ];
        $quotation->latestVersion?->update(['proposal_data' => $proposal]);

        $this->transport->queue = [
            '<Response><Make Name="FORD"><Model Name="FOCUS"/></Make></Response>',
            '<Response><Make Name="FORD"><Model Name="FOCUS"><Specs><Spec Identifier="55500001"><Type>ZETEC</Type><EngineCapacity>999</EngineCapacity><YearProductionStarts>2018</YearProductionStarts><YearProductionEnd>2024</YearProductionEnd><AbiCode>11112222</AbiCode><CarPlanDefinition><Doors>5</Doors><BodyType>Hatchback</BodyType><FuelType>Petrol</FuelType><TransmissionType>Manual</TransmissionType></CarPlanDefinition></Spec></Specs></Model></Make></Response>',
        ];
        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'vehicle',
            'intent' => 'identify',
            'journey' => 'guided',
            'risk' => [
                'registration' => 'AB12CDE',
                'make' => 'FD',
                'model' => 'Focus Zetec',
                'year' => '2020',
                'engine_size' => '999',
            ],
        ])->assertRedirect();

        $this->assertSame(['getVehicleModels', 'getVehicleSpecs'], array_column($this->transport->calls, 'operation'));
        $this->assertStringNotContainsString('<Registration', $this->transport->calls[0]['parameters']['requestXML']);
        $stored = $quotation->fresh()->latestVersion?->proposal_data['open_gi_vehicle'] ?? [];
        $this->assertSame('11112222', $stored['abi_code'] ?? null);
        $this->assertSame('automatic', $stored['confirmation_method'] ?? null);
        $this->assertSame('AB12CDE', $quotation->fresh()->latestVersion?->proposal_data['motor_risk']['values']['registration'] ?? null);
        $this->assertSame('open_gi', $stored['provider'] ?? null);
        $this->assertSame('getVehicleSpecs', $stored['operation'] ?? null);
    }

    public function test_private_car_search_uses_nvt_details_and_an_open_gi_abi_code(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.vehicle_lookup_enabled' => true,
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/getDVLAAPI',
        ]);
        Http::fake([
            'https://nvt.test/getDVLAAPI' => function ($request) {
                $registration = (string) ($request->data()['Registration'] ?? '');

                return Http::response($this->nvtVehicle($registration));
            },
        ]);

        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $admin = $this->staff('super-administrator', $allSport);
        $ambiguous = $this->quotation($admin, $allSport);
        $saloon = $this->quotation($admin, $allSport);
        $single = $this->quotation($admin, $allSport);
        $missing = $this->quotation($admin, $allSport);
        $ford = $this->quotation($admin, $allSport);
        $this->risk($ambiguous);
        $this->risk($saloon);
        $this->risk($single);
        $this->risk($missing);
        $this->risk($ford);

        $this->postJson(route('quote.private-car.vehicle'), ['registration' => 'LO70MHN'])
            ->assertOk()
            ->assertJsonPath('called', true)
            ->assertJsonPath('nvt', true)
            ->assertJsonPath('saved', false)
            ->assertJsonPath('vehicle.make', 'Mercedes-Benz')
            ->assertJsonPath('vehicle.model', 'A 250 AMG Line E Auto')
            ->assertJsonPath('vehicle.nvt_abi_code', '32133641')
            ->assertJsonMissingPath('vehicle.abi_code');
        $this->postJson(route('quote.taxi.vehicle'), ['registration' => 'LO70MHN'])
            ->assertOk()
            ->assertJsonPath('called', true)
            ->assertJsonPath('vehicle.abi_code', '32133641');
        $this->assertSame([], $this->transport->calls);

        $mercedesModels = '<Response><Make Name="MERCEDES-BENZ"><Model Name="A250"/><Model Name="A250E"/></Make></Response>';
        $mercedesSpecs = (string) file_get_contents(base_path('tests/Fixtures/open-gi-vehicle-specs.xml'));
        $this->transport->queue = array_merge(...array_fill(0, 3, [$mercedesModels, $mercedesSpecs, $mercedesSpecs]));

        $this->actingAs($admin)->postJson(route('quotations.agent.private-car-vehicle', $ambiguous), ['registration' => 'LO70MHN'])
            ->assertOk()
            ->assertJsonPath('saved', true)
            ->assertJsonPath('nvt', true)
            ->assertJsonPath('open_gi_abi', null)
            ->assertJsonPath('vehicle.engine_size', '1332')
            ->assertJsonPath('vehicle.fuel', 'Petrol');
        $ambiguous->refresh();
        $ambiguousValues = $ambiguous->latestVersion?->proposal_data['motor_risk']['values'] ?? [];
        $ambiguousSnapshot = json_decode((string) ($ambiguousValues['vehicle_lookup_snapshot'] ?? ''), true);
        $ambiguousLookup = $ambiguous->latestVersion?->proposal_data['open_gi_lookup'] ?? [];
        $this->assertSame('Mercedes-Benz', $ambiguousValues['make'] ?? null);
        $this->assertSame('A 250 AMG Line E Auto', $ambiguousValues['model'] ?? null);
        $this->assertSame('2020', $ambiguousValues['year'] ?? null);
        $this->assertSame('1332', $ambiguousValues['engine_size'] ?? null);
        $this->assertSame('32133641', $ambiguousSnapshot['nvt_abi_code'] ?? null);
        $this->assertArrayNotHasKey('abi_code', $ambiguousSnapshot);
        $this->assertArrayNotHasKey('open_gi_vehicle', $ambiguous->latestVersion?->proposal_data ?? []);
        $this->assertTrue($ambiguousLookup['fresh'] ?? false);
        $this->assertSame(['A250E', 'A250'], $ambiguousLookup['families'] ?? null);
        $this->assertSame(['getVehicleModels', 'getVehicleSpecs', 'getVehicleSpecs'], array_column($this->transport->calls, 'operation'));
        $this->assertStringContainsString('<Make>MERCEDES-BENZ</Make>', $this->transport->calls[0]['parameters']['requestXML']);
        $this->assertStringContainsString('<Model>A250E</Model>', $this->transport->calls[1]['parameters']['requestXML']);
        $this->assertStringContainsString('<Model>A250</Model>', $this->transport->calls[2]['parameters']['requestXML']);
        $this->assertStringNotContainsString('<Registration', $this->transport->calls[1]['parameters']['requestXML']);
        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $ambiguous, 'journey' => 'guided', 'step' => 'vehicle']))
            ->assertOk()
            ->assertSee('Saloon')
            ->assertSee('Hatchback')
            ->assertSee('32133641')
            ->assertSee('32133640')
            ->assertSee('Choose the specification')
            ->assertSee('Fresh Open GI lookup performed: Yes')
            ->assertSee('Alternative matching ABIs')
            ->assertDontSee('The NVT reference matches this Open GI ABI');

        $this->actingAs($admin)->postJson(route('quotations.agent.private-car-vehicle', $saloon), ['registration' => 'LO70SAL'])
            ->assertOk()
            ->assertJsonPath('open_gi_abi', '32133641');
        $saloon->refresh();
        $saloonVehicle = $saloon->latestVersion?->proposal_data['open_gi_vehicle'] ?? [];
        $this->assertSame('open_gi', $saloonVehicle['provider'] ?? null);
        $this->assertSame('getVehicleSpecs', $saloonVehicle['operation'] ?? null);
        $this->assertSame('32133641', $saloonVehicle['abi_code'] ?? null);
        $this->assertSame('29803026', $saloonVehicle['identifier'] ?? null);
        $this->assertSame('A250E', $saloonVehicle['model_family'] ?? null);
        $this->assertSame('MERCEDES-BENZ', $saloonVehicle['make'] ?? null);
        $this->assertSame('automatic', $saloonVehicle['confirmation_method'] ?? null);
        $this->assertSame($saloon->latestVersion?->id, $saloonVehicle['version_id'] ?? null);
        $this->assertNotSame('99999999', $saloonVehicle['abi_code'] ?? null);
        $prepared = app(MotorQuotePreparation::class)->prepare($saloon);
        $this->assertStringContainsString('<ABICode>32133641</ABICode>', $prepared['xml']);
        $this->assertStringNotContainsString('<ABICode>99999999</ABICode>', $prepared['xml']);

        $this->actingAs($admin)->postJson(route('quotations.agent.private-car-vehicle', $single), ['registration' => 'LO70A250'])
            ->assertOk()
            ->assertJsonPath('open_gi_abi', '32130001');
        $this->assertSame('automatic', $single->fresh()->latestVersion?->proposal_data['open_gi_vehicle']['confirmation_method'] ?? null);
        $this->assertCount(8, $this->transport->calls);
        $this->assertNotContains('getQuote', array_column($this->transport->calls, 'operation'));

        $this->transport->queue = [
            '<Response><Make Name="TESLA"></Make></Response>',
            '<Response><Make Name="FORD"><Model Name="FOCUS"/></Make></Response>',
            '<Response><Make Name="FORD"><Model Name="FOCUS"><Specs><Spec Identifier="55500001"><Type>ZETEC</Type><EngineCapacity>999</EngineCapacity><YearProductionStarts>2018</YearProductionStarts><YearProductionEnd>2024</YearProductionEnd><AbiCode>11112222</AbiCode><CarPlanDefinition><Doors>5</Doors><BodyType>Hatchback</BodyType><FuelType>Petrol</FuelType><TransmissionType>Manual</TransmissionType></CarPlanDefinition></Spec></Specs></Model></Make></Response>',
        ];
        $this->actingAs($admin)->postJson(route('quotations.agent.private-car-vehicle', $missing), ['registration' => 'TE22SLA'])
            ->assertOk()
            ->assertJsonPath('saved', true)
            ->assertJsonPath('open_gi_abi', null);
        $missing->refresh();
        $this->assertSame('Tesla', $missing->latestVersion?->proposal_data['motor_risk']['values']['make'] ?? null);
        $this->assertSame('TE22SLA', $missing->latestVersion?->proposal_data['motor_risk']['values']['registration'] ?? null);
        $this->assertArrayNotHasKey('open_gi_vehicle', $missing->latestVersion?->proposal_data ?? []);
        $this->actingAs($admin)->put(route('quotations.agent.update', $missing), [
            'section' => 'vehicle',
            'journey' => 'guided',
            'risk' => [
                'registration' => 'TE22SLA',
                'make' => 'Tesla',
                'model' => 'Model 3',
                'year' => '2020',
                'engine_size' => '1',
            ],
        ])->assertRedirect();
        $this->assertSame('TE22SLA', $missing->fresh()->latestVersion?->proposal_data['motor_risk']['values']['registration'] ?? null);
        $this->assertArrayNotHasKey('open_gi_vehicle', $missing->fresh()->latestVersion?->proposal_data ?? []);

        $this->actingAs($admin)->postJson(route('quotations.agent.private-car-vehicle', $ford), ['registration' => 'FD20CUS'])
            ->assertOk()
            ->assertJsonPath('open_gi_abi', '11112222');
        $this->assertSame(['getVehicleModels', 'getVehicleModels', 'getVehicleSpecs'], array_slice(array_column($this->transport->calls, 'operation'), -3));
        $this->assertStringNotContainsString('<Registration', $this->transport->calls[array_key_last($this->transport->calls)]['parameters']['requestXML']);
        $fordVehicle = $ford->fresh()->latestVersion?->proposal_data['open_gi_vehicle'] ?? [];
        $this->assertSame('11112222', $fordVehicle['abi_code'] ?? null);
        $this->assertSame('open_gi', $fordVehicle['provider'] ?? null);
        $this->assertSame('getVehicleSpecs', $fordVehicle['operation'] ?? null);
        $this->assertSame('automatic', $fordVehicle['confirmation_method'] ?? null);
        $this->assertNotSame('88888888', $fordVehicle['abi_code'] ?? null);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://nvt.test/getDVLAAPI');
        $this->assertNotContains('getQuote', array_column($this->transport->calls, 'operation'));
    }

    public function test_each_registration_search_requests_a_fresh_open_gi_specification(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.vehicle_lookup_enabled' => true,
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/getDVLAAPI',
        ]);
        Http::fake([
            'https://nvt.test/getDVLAAPI' => fn () => Http::response($this->nvtVehicle('LO70MHN')),
        ]);
        $models = '<Response><Make Name="MERCEDES-BENZ"><Model Name="A250E"/></Make></Response>';
        $specs = (string) file_get_contents(base_path('tests/Fixtures/open-gi-vehicle-specs.xml'));
        $this->transport->queue = [$models, $specs, $models, $specs];
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $admin = $this->staff('super-administrator', $allSport);
        $quotation = $this->quotation($admin, $allSport);
        $this->risk($quotation);

        $this->actingAs($admin)->postJson(route('quotations.agent.private-car-vehicle', $quotation), ['registration' => 'LO70MHN'])->assertOk();
        $first = $quotation->fresh()->latestVersion?->proposal_data['open_gi_lookup']['retrieved_at'] ?? null;
        $this->actingAs($admin)->postJson(route('quotations.agent.private-car-vehicle', $quotation), ['registration' => 'LO70MHN'])->assertOk();
        $second = $quotation->fresh()->latestVersion?->proposal_data['open_gi_lookup']['retrieved_at'] ?? null;

        $this->assertSame(['getVehicleModels', 'getVehicleSpecs', 'getVehicleModels', 'getVehicleSpecs'], array_column($this->transport->calls, 'operation'));
        $this->assertNotContains('getQuote', array_column($this->transport->calls, 'operation'));
        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertTrue($quotation->fresh()->latestVersion?->proposal_data['open_gi_lookup']['fresh'] ?? false);
        $this->assertSame(['A250E'], $quotation->fresh()->latestVersion?->proposal_data['open_gi_lookup']['families'] ?? null);
    }

    public function test_changing_registration_replaces_the_make_and_clears_the_previous_abi(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.vehicle_lookup_enabled' => true,
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/getDVLAAPI',
        ]);
        Http::fake([
            'https://nvt.test/getDVLAAPI' => function ($request) {
                $registration = (string) ($request->data()['Registration'] ?? '');

                return Http::response($this->nvtVehicle($registration));
            },
        ]);
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $settings = app(HostedQuotesSettings::class);
        $list = HostedQuoteList::query()->create([
            'brand_id' => $riviera->id,
            'environment' => 'uat',
            'ogi_product' => 'Motor',
            'country' => 'UK',
            'requestor_fingerprint' => $settings->fingerprint($allSport),
            'list_name' => 'UQR26',
            'checksum' => 'registration-switch',
            'fetch_status' => 'success',
            'source' => 'provider',
            'last_success_at' => now(),
        ]);
        foreach (['MC' => 'MERCEDES-BENZ', 'FT' => 'FIAT AUTOMOBILES'] as $code => $description) {
            $list->values()->create([
                'vt' => $code,
                'vt_code' => $code,
                'vt_description' => $description,
                'abi_code' => '',
                'status' => 'active',
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);
        }
        $admin = $this->staff('super-administrator', $allSport);
        $quotation = $this->quotation($admin, $allSport);
        $this->risk($quotation);
        $quotation->latestVersion?->update([
            'proposal_data' => array_merge($quotation->latestVersion->proposal_data ?? [], [
                'open_gi_vehicle' => ['abi_code' => '32133641', 'identifier' => '29803026', 'provider' => 'open_gi', 'operation' => 'getVehicleSpecs'],
            ]),
        ]);
        $emptySpecs = '<Response><Make Name="MERCEDES-BENZ"><Model Name="A250E"></Model></Make></Response>';
        $this->transport->queue = [$emptySpecs, $emptySpecs, $emptySpecs, $emptySpecs, $emptySpecs, $emptySpecs];

        $this->actingAs($admin)->postJson(route('quotations.agent.private-car-vehicle', $quotation), ['registration' => 'LO70MHN'])->assertOk();
        $mercedes = $quotation->fresh()->latestVersion?->proposal_data ?? [];
        $this->assertSame('MC', $mercedes['motor_risk']['values']['make'] ?? null);
        $this->assertSame('A 250 AMG Line E Auto', $mercedes['motor_risk']['values']['model'] ?? null);
        $this->assertArrayNotHasKey('open_gi_vehicle', $mercedes);

        $this->actingAs($admin)->postJson(route('quotations.agent.private-car-vehicle', $quotation), ['registration' => 'MJ09HBY'])->assertOk();
        $fiat = $quotation->fresh()->latestVersion?->proposal_data ?? [];
        $this->assertSame('FT', $fiat['motor_risk']['values']['make'] ?? null);
        $this->assertSame('Panda Active Eco', $fiat['motor_risk']['values']['model'] ?? null);
        $this->assertSame('A01', $fiat['motor_risk']['values']['occupation'] ?? null);
        $this->assertArrayNotHasKey('open_gi_vehicle', $fiat);
        $this->assertNotSame('32133641', $fiat['open_gi_vehicle']['abi_code'] ?? null);

        $this->actingAs($admin)->postJson(route('quotations.agent.private-car-vehicle', $quotation), ['registration' => 'LO70MHN'])->assertOk();
        $restored = $quotation->fresh()->latestVersion?->proposal_data ?? [];
        $this->assertSame('MC', $restored['motor_risk']['values']['make'] ?? null);
        $this->assertSame('A 250 AMG Line E Auto', $restored['motor_risk']['values']['model'] ?? null);
        $this->assertNotContains('getQuote', array_column($this->transport->calls, 'operation'));
    }

    /**
     * @return array<string, mixed>
     */
    private function nvtVehicle(string $registration): array
    {
        $vehicles = [
            'LO70MHN' => ['Mercedes-Benz', 'A 250 AMG Line E Auto', '1332', '32133641', 'Automatic', null],
            'LO70SAL' => ['Mercedes-Benz', 'A 250 AMG Line E Auto', '1332', '99999999', 'Automatic', 'Saloon'],
            'LO70A250' => ['Mercedes-Benz', 'A 250 AMG Line Auto', '1991', '99999999', 'Automatic', null],
            'TE22SLA' => ['Tesla', 'Model 3', '1', '77777777', 'Automatic', null],
            'FD20CUS' => ['Ford', 'Focus Zetec', '999', '88888888', 'Manual', 'Hatchback'],
            'MJ09HBY' => ['Fiat', 'Panda Active Eco', '1242', '16548801', 'Manual', 'Hatchback'],
        ];
        [$make, $model, $engine, $abi, $transmission, $body] = $vehicles[$registration];
        $vehicle = [
            'Make' => $make,
            'Model' => $model,
            'FuelType' => 'Petrol',
            'Transmission' => $transmission,
            'YearOfRegistration' => '2020',
            'EngineSize' => $engine,
            'ABICode' => $abi,
        ];

        if ($body !== null) {
            $vehicle['BodyType'] = $body;
        }

        return [
            'Status' => 'Success',
            'Content' => ['DLVAResult' => ['Vehicle' => $vehicle]],
        ];
    }

    private function pricedResponse(string $reference, string $premium): string
    {
        return '<Response><QuoteRequest ChargeBasis="P" Id="99" brokerRef="OGI001"><Quotes ref="'.$reference.'"><Quote seq="1"><Premium>'.$premium.'</Premium><VolXS>100</VolXS><TotalXS>250</TotalXS><IPT>44.34</IPT><InsurerName>Example Insurer</InsurerName><SchemeReference>PC01</SchemeReference></Quote><Quote seq="2"><Premium>0</Premium><ReferOrRefuse>REFUSE</ReferOrRefuse><ReferOrRefuseReason>BASE RATE</ReferOrRefuseReason><InsurerName>Example Refusal</InsurerName><SchemeReference>TX01</SchemeReference></Quote></Quotes></QuoteRequest></Response>';
    }

    private function quotation(User $user, Brand $brand): Quotation
    {
        $email = 'casey.'.str()->random(8).'@example.com';
        $this->actingAs($user)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'email' => $email,
        ])->assertRedirect();

        return Quotation::query()->where('brand_id', $brand->id)->whereHas('customer', fn ($query) => $query->where('email', $email))->firstOrFail();
    }

    private function risk(Quotation $quotation): void
    {
        $quotation->latestVersion?->update(['proposal_data' => $this->proposal()]);
        $quotation->unsetRelation('latestVersion');
    }

    /**
     * @return array<string, mixed>
     */
    private function proposal(): array
    {
        $values = [
            'registration' => 'LO70MHN',
            'make' => 'MC',
            'year' => '2020',
            'engine_size' => '1332',
            'vehicle_lookup_snapshot' => json_encode([
                'make' => 'Mercedes-Benz',
                'model' => 'A 250 AMG Line E Auto',
                'year' => '2020',
                'engine_size' => '1332',
                'fuel' => 'Petrol',
                'transmission' => 'Automatic',
                'abi_code' => '32133641',
            ]),
            'vehicle_value' => '8000',
            'postcode' => 'WR2 6NJ',
            'address_line_1' => '1 Example Street',
            'city' => 'Worcester',
            'date_of_birth' => '1966-05-01',
            'licence_date' => '1994-09-01',
            'model' => 'A 250 AMG Line E Auto',
            'sporting_profession' => 'No',
            'inception_date' => '2026-12-01',
            'voluntary_excess' => '100',
            'private_mileage' => '8000',
            'business_mileage' => '0',
            'ncb_years' => '3',
            'industry' => 'office services',
            'fuel' => '002',
            'owner' => '1',
            'keeper' => '1',
            'overnight_parking' => '4',
            'occupation' => 'A01',
            'employment_status' => 'E',
            'employer_business_type' => '510',
            'occupation_full_time' => 'N',
            'marital_status' => 'M',
            'licence_type' => 'F',
            'cover_type' => '01',
            'vehicle_modified' => 'N',
            'convictions' => 'N',
            'claims' => 'N',
            'insurance_refused' => 'N',
            'insurance_cancelled' => 'N',
            'permitted_drivers' => '1',
            'commuting' => 'N',
            'personal_business' => 'N',
            'employer_business' => 'N',
            'another_business' => 'N',
            'carriage_of_goods' => 'N',
            'extended_use' => 'N',
            'additional_driver_choice' => 'no',
        ];
        $selections = [];

        foreach ([
            'fuel' => '002',
            'owner' => '1',
            'keeper' => '1',
            'overnight_parking' => '4',
            'occupation' => 'A01',
            'employment_status' => 'E',
            'employer_business_type' => '510',
            'occupation_full_time' => 'N',
            'marital_status' => 'M',
            'licence_type' => 'F',
            'cover_type' => '01',
            'vehicle_modified' => 'N',
            'convictions' => 'N',
            'claims' => 'N',
            'insurance_refused' => 'N',
            'insurance_cancelled' => 'N',
            'permitted_drivers' => '1',
            'commuting' => 'N',
            'personal_business' => 'N',
            'employer_business' => 'N',
            'another_business' => 'N',
            'carriage_of_goods' => 'N',
            'extended_use' => 'N',
        ] as $name => $code) {
            $selections[$name] = [
                'code' => $code,
                'label' => $code,
                'provider_code' => true,
                'abi_code' => $code,
                'vt_code' => $code,
            ];
        }

        $selections['make'] = [
            'code' => 'MC',
            'label' => 'MERCEDES-BENZ',
            'provider_code' => true,
            'vt_code' => 'MC',
            'vt_description' => 'MERCEDES-BENZ',
            'abi_code' => '',
        ];
        $selections['fuel']['vt_description'] = 'Petrol';
        $selections['fuel']['abi_description'] = 'Petrol';

        return [
            'motor_risk' => [
                'values' => $values,
                'selections' => $selections,
                'additional_drivers' => [],
                'additional_driver_choice' => 'no',
            ],
        ];
    }

    private function sporting(Quotation $quotation, string $value): void
    {
        $proposal = $quotation->latestVersion?->proposal_data;
        $proposal['motor_risk']['values']['sporting_profession'] = $value;
        $quotation->latestVersion?->update(['proposal_data' => $proposal]);
        $quotation->unsetRelation('latestVersion');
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
