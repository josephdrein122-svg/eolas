<?php

namespace Tests\Feature;

use App\Integrations\Nvt\NvtClient;
use App\Integrations\Nvt\NvtQuoteMapper;
use App\Integrations\OpenGi\OpenGiExpandedMapping;
use App\Integrations\OpenGi\OpenGiFieldRegistry;
use App\Integrations\OpenGi\OpenGiInterchangeContract;
use App\Integrations\OpenGi\OpenGiInterchangeMessage;
use App\Integrations\OpenGi\OpenGiInterchangeResponse;
use App\Integrations\OpenGi\OpenGiInterchangeTimeout;
use App\Integrations\OpenGi\OpenGiInterchangeTransport;
use App\Models\Brand;
use App\Models\HostedQuoteList;
use App\Models\InsurerQuoteSelection;
use App\Models\OpenGiComprehensivePreview;
use App\Models\OpenGiFieldCheck;
use App\Models\OpenGiTransfer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuoteHandoff;
use App\Models\QuoteVersion;
use App\Models\Role;
use App\Models\SimulatedPayment;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenGiInterchangeTest extends TestCase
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
        Http::fake();
    }

    public function test_the_interchange_contract_names_process_message_parameters(): void
    {
        $contract = app(OpenGiInterchangeContract::class)->describe(
            base_path('tests/Fixtures/open-gi/OpenInterchange.wsdl'),
        );

        $this->assertTrue($contract['loaded']);
        $this->assertSame('OpenInterchange', $contract['service']);
        $this->assertSame('OpenInterchangePort', $contract['port']);
        $this->assertSame('processMessage', $contract['operation']);
        $this->assertSame(OpenGiInterchangeContract::PARAMETERS, $contract['parameters']);
    }

    public function test_a_private_car_preview_uses_saved_details_and_does_not_send(): void
    {
        [$agent, $quotation] = $this->quotation();
        $this->risk($quotation);

        $preview = app(OpenGiInterchangeMessage::class)->build($quotation, 'no_insurer');

        $this->assertStringContainsString('<Char20.1>create-apm</Char20.1>', $preview['xml']);
        $this->assertStringContainsString('<queue>1</queue>', $preview['xml']);
        $this->assertStringContainsString('<branch>1</branch>', $preview['xml']);
        $this->assertStringContainsString('Joe Example', $preview['xml']);
        $this->assertStringContainsString('1 &lt;Lane&gt; &amp; Co', $preview['xml']);
        $this->assertStringContainsString('<DOB>02/04/1980</DOB>', $preview['xml']);
        $this->assertStringContainsString('<cover.date>01/12/2026</cover.date>', $preview['xml']);
        $this->assertStringContainsString('<private.mileage>8000</private.mileage>', $preview['xml']);
        $this->assertStringNotContainsString('CDATA', $preview['xml']);
        $this->assertStringNotContainsString('<Ptype>', $preview['xml']);
        $this->assertStringNotContainsString('TX', $preview['xml']);
        $this->assertStringNotContainsString('Professional cyclist', $preview['xml']);
        $this->assertStringNotContainsString('Side Driver', $preview['xml']);
        $this->assertStringNotContainsString('<INSURER>', $preview['xml']);
        $this->assertContains('Private Car policy type is not confirmed', $preview['missing']);
        $this->assertTrue(collect($preview['notes'])->contains(fn (string $note): bool => str_contains($note, 'sendToBroker')));

        config(['integrations.providers.open_gi_interchange.private_car_policy_type' => 'TX']);
        $rejected = app(OpenGiInterchangeMessage::class)->build($quotation->fresh(), 'no_insurer');
        $this->assertStringNotContainsString('<Ptype>', $rejected['xml']);

        config(['integrations.providers.open_gi_interchange.private_car_policy_type' => 'PC-TEST']);
        $configured = app(OpenGiInterchangeMessage::class)->build($quotation->fresh(), 'no_insurer');
        $this->assertStringContainsString('<Ptype>PC-TEST</Ptype>', $configured['xml']);
        $this->assertStringNotContainsString('TX', $configured['xml']);

        config([
            'integrations.providers.open_gi_interchange.licence_key' => 'test-licence-value',
            'integrations.providers.open_gi_interchange.mars_reference' => 'test-mars',
            'integrations.providers.open_gi_interchange.b_number' => 'test-b',
        ]);
        $envelope = app(OpenGiInterchangeMessage::class)->build($quotation->fresh(), 'no_insurer');

        foreach (OpenGiInterchangeContract::PARAMETERS as $parameter) {
            $this->assertStringContainsString($parameter, $envelope['envelope']);
        }

        $redacted = app(OpenGiInterchangeMessage::class)->redact($envelope['envelope']);
        $this->assertStringNotContainsString('test-licence-value', $redacted);
        $this->assertStringContainsString('[redacted]', $redacted);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Send to Broker')
            ->assertDontSee('test-licence-value');

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'opengi']))
            ->assertOk()
            ->assertSee('Transmission is not authorised. No Open GI request has been sent.')
            ->assertDontSee('test-licence-value');

        $this->actingAs($agent)->post(route('quotations.open-gi-transfer', $quotation), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi');

        $this->assertSame(0, OpenGiTransfer::query()->count());
        $this->assertSame(0, SimulatedPayment::query()->count());
        $this->assertNull($quotation->fresh()->provider_broker_reference);
        $this->assertNull($quotation->fresh()->simulated_broker_reference);
        Http::assertNothingSent();
    }

    public function test_a_confirmed_response_stores_the_broker_reference_without_payment(): void
    {
        [$agent, $quotation] = $this->quotation();
        $this->risk($quotation);
        $this->authorise();
        InsurerQuoteSelection::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion->id,
            'insurer_name' => 'ABC Insurance',
            'annual_premium' => '1055.90',
            'snapshot' => ['quote_reference' => 'RIV-KEEP'],
            'selected_at' => now(),
        ]);
        $this->actingAs($agent)->post(route('quotations.handoff', $quotation), [
            'kind' => 'selected_insurer',
            'confirmed' => '1',
        ])->assertRedirect();
        $simulated = $quotation->fresh()->simulated_broker_reference;
        $this->assertNotNull($simulated);

        $this->app->instance(OpenGiInterchangeTransport::class, new class implements OpenGiInterchangeTransport
        {
            public function processMessage(string $envelope): string
            {
                return (string) file_get_contents(base_path('tests/Fixtures/open-gi/process-message-confirmed.xml'));
            }
        });

        $this->actingAs($agent)->post(route('quotations.open-gi-transfer', $quotation), [
            'kind' => 'selected_insurer',
            'confirmed' => '1',
        ])->assertRedirect();

        $quotation->refresh();
        $transfer = OpenGiTransfer::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $handoff = QuoteHandoff::query()->where('quotation_id', $quotation->id)->firstOrFail();

        $this->assertSame('confirmed', $transfer->state);
        $this->assertSame('OGI-88421', $transfer->broker_reference);
        $this->assertSame('OGI-88421', $quotation->provider_broker_reference);
        $this->assertSame($simulated, $quotation->simulated_broker_reference);
        $this->assertNull($quotation->purchased_broker_reference);
        $this->assertNull($quotation->issued_policy_number);
        $this->assertSame('RIV-KEEP', $handoff->quote_reference);
        $this->assertSame(0, SimulatedPayment::query()->count());
        $this->assertStringNotContainsString('test-licence-value', (string) $transfer->request_xml);
        $this->assertStringNotContainsString('<INSURER>', (string) $transfer->request_xml);
        $this->assertSame('ABC Insurance', InsurerQuoteSelection::query()->where('quotation_id', $quotation->id)->value('insurer_name'));

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('OGI-88421')
            ->assertDontSee('Broker Ref');

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'opengi']))
            ->assertOk()
            ->assertSee('Prospect created in Open GI')
            ->assertSee('OGI-88421');

        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public function processMessage(string $envelope): string
            {
                $this->calls++;

                return '';
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);
        $this->actingAs($agent)->post(route('quotations.open-gi-transfer', $quotation), [
            'kind' => 'selected_insurer',
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi');
        $this->assertSame(0, $transport->calls);
        $this->assertSame(1, OpenGiTransfer::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_business_failure_is_not_a_successful_transfer(): void
    {
        [$agent, $quotation] = $this->quotation();
        $this->risk($quotation);
        $this->authorise();
        $this->app->instance(OpenGiInterchangeTransport::class, new class implements OpenGiInterchangeTransport
        {
            public function processMessage(string $envelope): string
            {
                return (string) file_get_contents(base_path('tests/Fixtures/open-gi/process-message-failed.xml'));
            }
        });

        $this->actingAs($agent)->post(route('quotations.open-gi-transfer', $quotation), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi');

        $quotation->refresh();
        $transfer = OpenGiTransfer::query()->firstOrFail();
        $this->assertSame('failed', $transfer->state);
        $this->assertNull($transfer->broker_reference);
        $this->assertNull($quotation->provider_broker_reference);
        $this->assertNull($quotation->simulated_broker_reference);
        $this->assertSame(0, SimulatedPayment::query()->count());
    }

    public function test_a_timeout_is_not_retried(): void
    {
        [$agent, $quotation] = $this->quotation();
        $this->risk($quotation);
        $this->authorise();
        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public function processMessage(string $envelope): string
            {
                $this->calls++;

                throw new OpenGiInterchangeTimeout('timed out');
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);

        $this->actingAs($agent)->post(route('quotations.open-gi-transfer', $quotation), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi');
        $this->actingAs($agent)->post(route('quotations.open-gi-transfer', $quotation), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi');

        $this->assertSame(1, $transport->calls);
        $this->assertSame(1, OpenGiTransfer::query()->count());
        $this->assertSame('unknown', OpenGiTransfer::query()->firstOrFail()->state);
        $this->assertNull($quotation->fresh()->provider_broker_reference);
        $this->assertNull($quotation->fresh()->simulated_broker_reference);
        $this->assertSame(0, SimulatedPayment::query()->count());
    }

    public function test_response_fixtures_distinguish_success_failure_and_queue(): void
    {
        $confirmed = OpenGiInterchangeResponse::parse((string) file_get_contents(base_path('tests/Fixtures/open-gi/process-message-confirmed.xml')));
        $failed = OpenGiInterchangeResponse::parse((string) file_get_contents(base_path('tests/Fixtures/open-gi/process-message-failed.xml')));
        $queued = OpenGiInterchangeResponse::parse((string) file_get_contents(base_path('tests/Fixtures/open-gi/process-message-queued.xml')));

        $this->assertSame('confirmed', $confirmed->outcome);
        $this->assertSame('OGI-88421', $confirmed->reference);
        $this->assertSame('failed', $failed->outcome);
        $this->assertNull($failed->reference);
        $this->assertSame('unknown', $queued->outcome);
        $this->assertNull($queued->reference);
        $this->assertSame('unknown', OpenGiInterchangeResponse::parse('<processMessageResponse></processMessageResponse>')->outcome);
    }

    public function test_diagnostics_list_the_blockers_without_sending_or_showing_secrets(): void
    {
        Http::fake();
        [$agent] = $this->quotation();
        $this->actingAs($agent)->get(route('integrations.open-gi'))->assertForbidden();

        $admin = User::factory()->create([
            'current_brand_id' => $agent->current_brand_id,
            'status' => 'active',
        ]);
        $admin->roles()->attach(
            Role::query()->where('slug', 'super-administrator')->firstOrFail()->id,
            ['brand_scope' => $agent->current_brand_id],
        );

        $this->actingAs($admin)->get(route('integrations.open-gi'))
            ->assertOk()
            ->assertSee('The OpenInterchange WSDL is not configured')
            ->assertSee('Private Car requires the confirmed policy type PC')
            ->assertSee('Switched off')
            ->assertDontSee('test-licence-value');
        Http::assertNothingSent();
    }

    public function test_a_driver_name_echo_does_not_confirm_the_prospect_name(): void
    {
        $request = '<xmlexecute><apmdata><prospect><p.cm><NAME>A</NAME></p.cm></prospect><apmpolicy><PC><name>A</name></PC></apmpolicy></apmdata></xmlexecute>';
        $response = '<xmlreply><apmdata><prospect><p.cm><refno>DRJX004</refno></p.cm></prospect><apmpolicy><pc><name>A</name></pc></apmpolicy></apmdata></xmlreply>';
        $name = collect(OpenGiInterchangeResponse::fields($request, $response))->firstWhere('tag', 'NAME');

        $this->assertSame('Included in XML, not echoed', $name['result']);
    }

    public function test_a_riviera_taxi_panel_prepares_tx_and_keeps_unmapped_answers_off_the_xml(): void
    {
        [$agent, $quotation] = $this->taxiQuotation();
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'answers' => [
                    'vehicle' => [
                        'registration' => 'LX17TXI',
                        'make' => 'LEV C',
                        'model' => 'TX4',
                    ],
                    'about' => [
                        'address_line_1' => '25 St Andrews Road',
                        'city' => 'Paignton',
                        'postcode' => 'TQ4 6HA',
                        'occupation' => 'Taxi driver',
                        'gender' => 'Male',
                        'phone' => '07700900123',
                        'email' => 'joe.taxi@example.com',
                    ],
                    'use' => [
                        'private_mileage' => '3000',
                        'business_mileage' => '25000',
                        'licensing_authority' => 'Torbay',
                    ],
                    'history' => [
                        'inception_date' => '2026-12-01',
                        'ncb_years' => '5',
                        'licence_type' => 'Full UK',
                        'aggregator_reference' => 'NVT-QUOTE-999',
                    ],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
        $this->openGiList($quotation, 'QRCA', [
            ['vt' => '317', 'code' => 'Tbay', 'description' => 'Torbay'],
        ]);
        $this->openGiList($quotation, 'UQR25', [
            ['vt' => '1', 'code' => 'M', 'description' => 'Male'],
        ]);

        $preview = app(OpenGiInterchangeMessage::class)->build($quotation->fresh(), 'no_insurer');
        $xml = $preview['xml'];

        $this->assertStringContainsString('<Char20.1>create-apm</Char20.1>', $xml);
        $this->assertStringContainsString('<branch>0</branch>', $xml);
        $this->assertStringContainsString('<branch>0</branch>', $preview['envelope']);
        $this->assertStringContainsString('<llauthority>Tbay</llauthority>', $xml);
        $this->assertStringNotContainsString('<llauthority>Torbay</llauthority>', $xml);
        $this->assertStringNotContainsString('<INSURER>', $xml);
        $this->assertStringNotContainsString('<Brand>', $xml);
        $this->assertStringContainsString('<Ptype>TX</Ptype>', $xml);
        $this->assertStringContainsString('<reg>LX17TXI</reg>', $xml);
        $this->assertStringContainsString('<private.mileage>3000</private.mileage>', $xml);
        $this->assertStringContainsString('<business.mileage>25000</business.mileage>', $xml);
        $this->assertStringContainsString('<own.ncb>5</own.ncb>', $xml);
        $this->assertStringNotContainsString('NVT-QUOTE-999', $xml);
        $this->assertStringNotContainsString('sendToBroker', $xml);
        $this->assertStringNotContainsString('Taxi driver', $xml);
        $this->assertStringNotContainsString('<NEGX', $xml);
        $this->assertStringNotContainsString('<TEMP', $xml);
        $this->assertStringNotContainsString('<GD', $xml);
        $this->assertLessThan(strpos($xml, '<p.py>'), strpos($xml, '<p.cm>'));
        $this->assertLessThan(strpos($xml, '<PC>'), strpos($xml, '<p.py>'));
        $this->assertLessThan(strpos($xml, '<CF>'), strpos($xml, '<PC>'));
        $this->assertLessThan(strpos($xml, '<business.mileage>'), strpos($xml, '<private.mileage>'));
        $this->assertStringContainsString('<sex>M</sex>', $xml);
        $this->assertStringNotContainsString('<sex>Male</sex>', $xml);
        $registry = app(OpenGiFieldRegistry::class);
        $this->assertTrue($registry->enabled('PC', 'llauthority'));
        $this->assertFalse($registry->enabled('p.py', 'INSURER'));
        $this->assertFalse($registry->enabled('NEGX', 'insurer'));
        $this->assertFalse($registry->enabled('CF', 'years.ncb'));
        $this->assertTrue(collect($preview['fields'])->contains(fn (array $field): bool => $field['label'] === 'Licensing authority' && $field['result'] === 'Sent'));
        $this->assertTrue(collect($preview['fields'])->contains(fn (array $field): bool => $field['label'] === 'Make' && str_contains($field['result'], 'Prepared for the comprehensive transfer as CF/make')));
        $this->assertTrue(collect($preview['fields'])->contains(fn (array $field): bool => $field['label'] === 'NEGX and EC' && str_contains($field['result'], 'Prepared for the comprehensive transfer')));
        $this->assertTrue(collect($preview['fields'])->contains(fn (array $field): bool => $field['label'] === 'TEMP and GD' && str_contains($field['result'], 'No confirmed create-apm destination')));
        $this->assertContains('Occupation', $preview['unmapped']);
        $this->assertContains('Driving licence', $preview['unmapped']);
        $this->assertContains('Make', $preview['unmapped']);

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'opengi']))
            ->assertOk()
            ->assertSee('LX17TXI')
            ->assertSee('Occupation')
            ->assertSee('Prospect transfer')
            ->assertSee('Saved, not in the verified fields')
            ->assertSee('No Open GI response has been recorded for this quotation.')
            ->assertDontSee('Comprehensive Open GI transfer')
            ->assertDontSee('NVT-QUOTE-999');

        $otherBrand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $outsider = User::factory()->create([
            'current_brand_id' => $otherBrand->id,
            'status' => 'active',
        ]);
        $outsider->brands()->attach($otherBrand->id, ['is_default' => true]);
        $outsider->roles()->attach(
            Role::query()->where('slug', 'sales-agent')->firstOrFail()->id,
            ['brand_scope' => $otherBrand->id],
        );

        $this->actingAs($outsider)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'opengi']))
            ->assertNotFound();

        $this->actingAs($agent)->post(route('quotations.open-gi-uat-preview', $quotation), [
            'include_unverified' => '1',
            'frames' => ['CF'],
        ])->assertForbidden();
    }

    public function test_a_uat_probe_sends_main_ncb_years_without_changing_the_normal_transfer(): void
    {
        [$agent, $quotation] = $this->taxiQuotation();
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'answers' => [
                    'vehicle' => [
                        'registration' => 'LX17TXI',
                        'make' => 'LEV C',
                        'model' => 'TX4',
                        'engine_size' => '1998',
                    ],
                    'about' => [
                        'address_line_1' => '25 St Andrews Road',
                        'city' => 'Paignton',
                        'postcode' => 'TQ4 6HA',
                        'occupation' => 'Taxi driver',
                    ],
                    'cover' => [
                        'ncb_years' => '5',
                        'inception_date' => '2026-12-01',
                        'voluntary_excess' => '250',
                    ],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
        InsurerQuoteSelection::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion->id,
            'insurer_name' => 'Eridge',
            'annual_premium' => '2100.00',
            'snapshot' => [
                'total' => '2032.14',
                'gross_premium' => '2032.14',
                'pre_ipt_premium' => '1814.52',
                'quote_reference' => '6716098790',
                'customer_total' => '2100.00',
            ],
            'selected_at' => now(),
        ]);
        $admin = User::factory()->create([
            'current_brand_id' => $quotation->brand_id,
            'status' => 'active',
        ]);
        $admin->brands()->attach($quotation->brand_id, ['is_default' => true]);
        $admin->roles()->attach(
            Role::query()->where('slug', 'super-administrator')->firstOrFail()->id,
            ['brand_scope' => $quotation->brand_id],
        );

        $production = app(OpenGiInterchangeMessage::class)->build($quotation->fresh(), 'selected_insurer');
        $this->assertStringContainsString('<own.ncb>5</own.ncb>', $production['xml']);
        $this->assertStringNotContainsString('<years.ncb>', $production['xml']);
        $this->assertStringNotContainsString('<NEGX', $production['xml']);
        $this->assertStringNotContainsString('Taxi driver', $production['xml']);

        $excluded = app(OpenGiExpandedMapping::class)->probe($quotation->fresh(), $production, ['CF'], ['CF/years.ncb'], false);
        $this->assertStringContainsString('<own.ncb>5</own.ncb>', $excluded['xml']);
        $this->assertStringNotContainsString('<years.ncb>', $excluded['xml']);
        $this->assertSame([], $excluded['submitted']);

        $comprehensive = app(OpenGiExpandedMapping::class)->probe($quotation->fresh(), $production, ['PC', 'CF', 'NEGX', 'EC'], [], true, ['CF/years.ncb']);
        $this->assertStringContainsString('<own.ncb>5</own.ncb>', $comprehensive['xml']);
        $this->assertStringNotContainsString('<years.ncb>', $comprehensive['xml']);
        $this->assertStringContainsString('<make>LEV C</make>', $comprehensive['xml']);
        $this->assertStringNotContainsString('<INSURER>', $comprehensive['xml']);

        $manager = User::factory()->create([
            'current_brand_id' => $quotation->brand_id,
            'status' => 'active',
        ]);
        $manager->brands()->attach($quotation->brand_id, ['is_default' => true]);
        $manager->roles()->attach(
            Role::query()->where('slug', 'manager')->firstOrFail()->id,
            ['brand_scope' => $quotation->brand_id],
        );

        $this->actingAs($manager)
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Send to Broker')
            ->assertDontSee('Comprehensive Open GI UAT transfer');

        $this->actingAs($manager)
            ->post(route('quotations.open-gi-uat-preview', $quotation), [
                'comprehensive' => '1',
            ])
            ->assertRedirect(route('quotations.show', $quotation).'#open-gi-transfer')
            ->assertSessionHas('open_gi_uat');
        $managerPreview = session('open_gi_uat');
        $this->assertStringContainsString('<make>LEV C</make>', $managerPreview['xml']);
        $this->assertStringContainsString('<NEGX>', $managerPreview['xml']);
        $this->assertStringContainsString('<EC>', $managerPreview['xml']);
        $this->assertStringContainsString('<own.ncb>5</own.ncb>', $managerPreview['xml']);
        $this->assertStringNotContainsString('<years.ncb>', $managerPreview['xml']);
        $this->assertStringNotContainsString('<INSURER>', $managerPreview['xml']);
        Http::assertNothingSent();

        $this->actingAs($admin)
            ->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'opengi']))
            ->assertOk()
            ->assertSee('Prospect transfer')
            ->assertDontSee('Send to Broker');

        $quotation->customer?->update([
            'phone' => '07700900123',
            'date_of_birth' => '1989-05-09',
        ]);
        $this->authorise();
        $preview = $this->actingAs($admin)->post(route('quotations.open-gi-uat-preview', $quotation), [
            'include_unverified' => '1',
            'frames' => ['CF', 'NEGX', 'EC'],
        ]);
        $preview->assertRedirect();
        $preview->assertSessionHas('open_gi_uat');
        $probe = session('open_gi_uat');
        $this->assertStringContainsString('<years.ncb>5</years.ncb>', $probe['xml']);
        $this->assertStringContainsString('<own.ncb>5</own.ncb>', $probe['xml']);
        $this->assertStringContainsString('<make>LEV C</make>', $probe['xml']);
        $this->assertStringContainsString('<model>TX4</model>', $probe['xml']);
        $this->assertStringContainsString('<engine.size>1998</engine.size>', $probe['xml']);
        $this->assertStringContainsString('<vol.xs>250.00</vol.xs>', $probe['xml']);
        $this->assertStringNotContainsString('<insurer>', $probe['xml']);
        $this->assertStringContainsString('<premium>2032.14</premium>', $probe['xml']);
        $this->assertStringContainsString('<net.premium>1814.52</net.premium>', $probe['xml']);
        $this->assertStringContainsString('<tran.ref>671609</tran.ref>', $probe['xml']);
        $this->assertStringContainsString('<tran.type>New Business</tran.type>', $probe['xml']);
        $this->assertStringContainsString('<webref>'.$quotation->reference.'</webref>', $probe['xml']);
        $this->assertStringNotContainsString('<original.prem>', $probe['xml']);
        $this->assertStringNotContainsString('<tran.type></tran.type>', $probe['xml']);
        $this->assertStringContainsString('<tran.value>2032.14</tran.value>', $probe['xml']);
        $this->assertStringNotContainsString('<aggregator>', $probe['xml']);
        $this->assertStringNotContainsString('<ocpregistered>', $probe['xml']);
        $this->assertStringNotContainsString('<INSURER>', $probe['xml']);
        $this->assertStringNotContainsString('<ins.scheme>', $probe['xml']);
        $this->assertStringNotContainsString('2100.00', $probe['xml']);
        $this->assertStringNotContainsString('Taxi driver', $probe['xml']);
        $this->assertSame(0, OpenGiTransfer::query()->count());
        Http::assertNothingSent();

        $this->actingAs($admin)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'include_unverified' => '1',
            'fields' => ['CF/years.ncb'],
        ])->assertSessionHasErrors('confirmed');
        $this->assertSame(0, OpenGiTransfer::query()->count());

        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public string $envelope = '';

            public function processMessage(string $envelope): string
            {
                $this->calls++;
                $this->envelope = $envelope;

                return (string) file_get_contents(base_path('tests/Fixtures/open-gi/process-message-confirmed.xml'));
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);
        $previewId = session('open_gi_comprehensive')['preview_id'];
        session()->forget('open_gi_comprehensive');

        $this->actingAs($admin)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi_uat');
        $this->assertSame(0, $transport->calls);
        $this->assertSame(0, OpenGiTransfer::query()->count());

        $this->actingAs($admin)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'preview_id' => $previewId,
            'confirmed' => '1',
        ])->assertRedirect();

        $transfer = OpenGiTransfer::query()->firstOrFail();
        $check = OpenGiFieldCheck::query()->where('field', 'years.ncb')->firstOrFail();
        $this->assertSame(1, $transport->calls);
        $this->assertStringContainsString('<years.ncb>5</years.ncb>', $transport->envelope);
        $this->assertStringContainsString('<make>LEV C</make>', $transport->envelope);
        $this->assertStringContainsString('<own.ncb>5</own.ncb>', $transport->envelope);
        $this->assertSame('uat_probe', $transfer->kind);
        $this->assertSame('confirmed', $transfer->state);
        $this->assertSame('accepted_response', $check->api_state);
        $this->assertNull($check->verified_at);
        $this->assertSame('CF', $check->frame);
        $this->assertSame('years.ncb', $check->field);
        $this->assertSame('5', $check->submitted_value);

        $this->actingAs($admin)->post(route('quotations.open-gi-uat-verify', $quotation), [
            'checks' => [$check->id],
            'confirmed_record' => '1',
        ])->assertRedirect();
        $this->assertNotNull($check->fresh()->verified_at);
        $this->assertSame(1, $transport->calls);

        $this->actingAs($admin)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'include_unverified' => '1',
            'fields' => ['CF/years.ncb'],
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi_uat');
        $this->assertSame(1, OpenGiTransfer::query()->count());
        $this->assertSame(1, $transport->calls);
        Http::assertNothingSent();
    }

    public function test_a_comprehensive_transfer_sends_the_preview_and_records_the_rejected_field(): void
    {
        [$agent, $quotation] = $this->taxiQuotation();
        $quotation->customer?->update([
            'phone' => '07700900123',
            'date_of_birth' => '1989-05-09',
        ]);
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'answers' => [
                    'vehicle' => [
                        'registration' => 'LX17TXI',
                        'make' => 'LEV C',
                    ],
                    'about' => [
                        'address_line_1' => '25 St Andrews Road',
                        'postcode' => 'TQ4 6HA',
                    ],
                    'cover' => [
                        'ncb_years' => '5',
                        'inception_date' => '2026-12-01',
                    ],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
        $manager = User::factory()->create([
            'current_brand_id' => $quotation->brand_id,
            'status' => 'active',
        ]);
        $manager->brands()->attach($quotation->brand_id, ['is_default' => true]);
        $manager->roles()->attach(
            Role::query()->where('slug', 'manager')->firstOrFail()->id,
            ['brand_scope' => $quotation->brand_id],
        );

        $this->actingAs($agent)->post(route('quotations.open-gi-uat-preview', $quotation), [
            'comprehensive' => '1',
        ])->assertRedirect();

        $this->actingAs($manager)
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Send to Broker')
            ->assertDontSee('Comprehensive Open GI UAT transfer');

        $this->actingAs($manager)->post(route('quotations.open-gi-uat-preview', $quotation), [
            'comprehensive' => '1',
        ])->assertRedirect(route('quotations.show', $quotation).'#open-gi-transfer');
        $preview = session('open_gi_comprehensive');
        $this->assertStringContainsString('<make>LEV C</make>', $preview['xml']);
        $this->assertStringNotContainsString('<years.ncb>', $preview['xml']);

        $this->authorise();
        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public string $envelope = '';

            public function processMessage(string $envelope): string
            {
                $this->calls++;
                $this->envelope = $envelope;

                if ($this->calls === 1) {
                    return '<processMessageResponse><status>Failed</status><error>OICXS: Unable to find vt entry CF/make, vt : UQR, LEV C</error></processMessageResponse>';
                }

                throw new OpenGiInterchangeTimeout('timed out');
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);

        $this->actingAs($manager)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'comprehensive' => '1',
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi_uat');

        $transfer = OpenGiTransfer::query()->firstOrFail();
        $check = OpenGiFieldCheck::query()->where('field', 'make')->firstOrFail();
        $this->assertSame(1, $transport->calls);
        $this->assertSame(1, OpenGiTransfer::query()->count());
        $this->assertSame('uat_probe', $transfer->kind);
        $this->assertSame('failed', $transfer->state);
        $this->assertStringContainsString('<make>LEV C</make>', $transport->envelope);
        $this->assertStringContainsString('<make>LEV C</make>', (string) $transfer->request_xml);
        $this->assertStringContainsString('Unable to find vt entry CF/make', (string) $transfer->message);
        $this->assertStringContainsString('CF/make was submitted as LEV C', (string) $transfer->message);
        $this->assertStringContainsString('The restricted transfer was not sent.', (string) $transfer->message);
        $this->assertSame('LEV C', $check->submitted_value);
        $this->assertSame('rejected', $check->api_state);
        $this->assertStringContainsString('Unable to find vt entry CF/make', (string) $check->note);
        $this->assertNull($quotation->fresh()->provider_broker_reference);

        $this->actingAs($manager)
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Unable to find vt entry CF/make')
            ->assertSee('CF/make was submitted as LEV C')
            ->assertSee('Send to Broker');

        $this->actingAs($manager)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'comprehensive' => '1',
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi_uat');
        $this->assertSame(2, $transport->calls);
        $this->assertTrue(OpenGiTransfer::query()->where('state', 'unknown')->exists());
        $this->assertNull($quotation->fresh()->provider_broker_reference);

        $this->actingAs($manager)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'comprehensive' => '1',
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi_uat');
        $this->assertSame(2, $transport->calls);
        $this->assertSame(2, OpenGiTransfer::query()->count());
    }

    public function test_a_stored_open_gi_description_resolves_licence_transmission_business_and_yes_no_answers(): void
    {
        [, $quotation] = $this->taxiQuotation();
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'answers' => [
                    'vehicle' => [
                        'registration' => 'LX17TXI',
                        'make' => 'LEV C',
                        'transmission' => 'Automatic',
                        'left_hand_drive' => 'N',
                    ],
                    'about' => [
                        'address_line_1' => '25 St Andrews Road',
                        'postcode' => 'TQ4 6HA',
                        'employment_code' => '703',
                    ],
                    'cover' => [
                        'kept_overnight' => '4',
                        'usage' => 'PRH',
                        'inception_date' => '2026-12-01',
                    ],
                    'licence' => ['licence_type' => 'F'],
                    'history' => [
                        'accidents' => 'no',
                        'convictions' => 'no',
                        'claims' => 'no',
                        'insurance_cancelled' => 'no',
                    ],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
        $this->nvtList('LicenceType', [
            ['code' => 'F', 'description' => 'Full UK - Manual'],
            ['code' => 'A', 'description' => 'Full UK - Automatic'],
        ]);
        $this->nvtList('Employer', [
            ['code' => '703', 'description' => 'Taxi Service'],
        ]);
        $this->nvtList('VehicleKeptNight', [
            ['code' => '4', 'description' => 'Driveway'],
        ]);
        $this->openGiList($quotation, 'field:Person/LicType', [
            ['vt' => '2', 'code' => 'F', 'description' => 'Full', 'abi' => 'Full (UK)'],
            ['vt' => '1', 'code' => 'P', 'description' => 'Provisional', 'abi' => 'Provisional (UK)'],
        ]);
        $this->openGiList($quotation, 'field:Vehicle/Transmission', [
            ['vt' => '1', 'code' => 'A', 'description' => 'Automatic', 'abi' => 'Automatic'],
            ['vt' => '2', 'code' => 'M', 'description' => 'Manual', 'abi' => 'Manual'],
        ]);
        $this->openGiList($quotation, 'field:Person/Occupation/BusType', [
            ['vt' => '886', 'code' => 'TiS', 'description' => 'Taxi Service', 'abi' => 'Taxi Service'],
            ['vt' => '1', 'code' => 'Priv', 'description' => 'Private Hire', 'abi' => 'Private Hire'],
        ]);
        $this->openGiList($quotation, 'field:Person/HasAccidents', [
            ['vt' => '1', 'code' => 'Y', 'description' => 'Yes', 'abi' => 'Yes'],
            ['vt' => '2', 'code' => 'N', 'description' => 'No', 'abi' => 'No'],
        ]);
        $this->openGiList($quotation, 'field:Policy/InsCancelled', [
            ['vt' => '1', 'code' => 'Y', 'description' => 'Yes', 'abi' => 'Yes'],
            ['vt' => '2', 'code' => 'N', 'description' => 'No', 'abi' => 'No'],
        ]);
        $this->openGiList($quotation, 'UQR33', [
            ['vt' => '4', 'code' => 'R', 'description' => 'Public Road', 'abi' => 'Kept On Public Road'],
            ['vt' => '3', 'code' => 'd', 'description' => 'Parked on Drive', 'abi' => 'Parked On Drive'],
        ]);

        $production = app(OpenGiInterchangeMessage::class)->build($quotation->fresh(), 'no_insurer');
        $probe = app(OpenGiExpandedMapping::class)->probe($quotation->fresh(), $production, ['PC', 'CF', 'NEGX', 'EC'], [], true, ['CF/years.ncb']);

        $this->assertStringContainsString('<licence>F</licence>', $probe['xml']);
        $this->assertStringContainsString('<gears>A</gears>', $probe['xml']);
        $this->assertStringContainsString('<ft.bus.cat>TiS</ft.bus.cat>', $probe['xml']);
        $this->assertStringContainsString('<accconv>N</accconv>', $probe['xml']);
        $this->assertStringContainsString('<inscancelled>N</inscancelled>', $probe['xml']);
        $this->assertStringContainsString('<parking>d</parking>', $probe['xml']);
        $this->assertStringNotContainsString('<lhd>', $probe['xml']);
        $this->assertStringNotContainsString('<hire>', $probe['xml']);
        $this->assertStringNotContainsString('703', $probe['xml']);
        $this->assertStringNotContainsString('PRH', $probe['xml']);
        $this->assertStringNotContainsString('>R<', $probe['xml']);
    }

    public function test_body_and_insurer_codes_come_from_exact_brand_lists_and_a_stale_preview_is_not_sent(): void
    {
        [, $quotation] = $this->taxiQuotation();
        $quotation->customer?->update([
            'phone' => '07700900123',
            'date_of_birth' => '1989-05-09',
        ]);
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'answers' => [
                    'vehicle' => [
                        'registration' => 'LX17TXI',
                        'make' => 'LEV C',
                        'body' => '4 Door Saloon',
                    ],
                    'about' => [
                        'address_line_1' => '25 St Andrews Road',
                        'postcode' => 'TQ4 6HA',
                    ],
                    'cover' => ['inception_date' => '2026-12-01'],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
        InsurerQuoteSelection::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion?->id,
            'insurer_name' => 'Eridge',
            'annual_premium' => '1136.16',
            'snapshot' => ['quote_reference' => 'RIV-KEEP', 'total' => '1136.16'],
            'selected_at' => now(),
        ]);
        $manager = User::factory()->create([
            'current_brand_id' => $quotation->brand_id,
            'status' => 'active',
        ]);
        $manager->brands()->attach($quotation->brand_id, ['is_default' => true]);
        $manager->roles()->attach(
            Role::query()->where('slug', 'manager')->firstOrFail()->id,
            ['brand_scope' => $quotation->brand_id],
        );

        $this->actingAs($manager)->post(route('quotations.open-gi-uat-preview', $quotation), [
            'comprehensive' => '1',
        ])->assertRedirect();
        $this->assertStringContainsString('<body>S</body>', session('open_gi_uat')['xml']);
        $this->assertStringNotContainsString('<insurer>', session('open_gi_uat')['xml']);
        $this->actingAs($manager)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'opengi']))
            ->assertOk()
            ->assertSee('Enumeration diagnostics')
            ->assertSee('4 Door Saloon')
            ->assertSee('Eridge')
            ->assertSee('QR47')
            ->assertSee('INSC')
            ->assertSee('List not stored')
            ->assertDontSee('Omit CF/body');

        $otherBrand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $this->openGiList($quotation, 'QR47', [
            ['vt' => '1', 'code' => 'OTHER', 'description' => '4 Door Saloon'],
        ], $otherBrand);
        $this->openGiList($quotation, 'INSC', [
            ['vt' => '1', 'code' => 'OTHER', 'description' => 'Eridge'],
        ], $otherBrand);
        $this->openGiList($quotation, 'QR47', [
            ['vt' => '2', 'code' => '4D', 'description' => '4 Door'],
        ]);
        $this->openGiList($quotation, 'INSC', [
            ['vt' => '2', 'code' => 'EIN', 'description' => 'Eridge Insurance'],
        ]);

        $this->actingAs($manager)->post(route('quotations.open-gi-uat-preview', $quotation), [
            'comprehensive' => '1',
        ])->assertRedirect();
        $this->assertStringNotContainsString('<body>', session('open_gi_uat')['xml']);
        $this->assertStringNotContainsString('<insurer>', session('open_gi_uat')['xml']);
        $this->assertStringNotContainsString('OTHER', session('open_gi_uat')['xml']);
        $this->actingAs($manager)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'opengi']))
            ->assertOk()
            ->assertSee('No exact match')
            ->assertSee('4D — 4 Door')
            ->assertSee('EIN — Eridge Insurance');

        HostedQuoteList::query()->where('brand_id', $quotation->brand_id)->where('list_name', 'QR47')->firstOrFail()->values()->create([
            'abi_code' => '', 'vt' => '3', 'vt_code' => 'S4', 'vt_description' => '4 Door Saloon', 'abi_description' => '',
            'status' => 'active', 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
        HostedQuoteList::query()->where('brand_id', $quotation->brand_id)->where('list_name', 'INSC')->firstOrFail()->values()->create([
            'abi_code' => '', 'vt' => '3', 'vt_code' => 'ERG', 'vt_description' => 'Eridge', 'abi_description' => '',
            'status' => 'active', 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
        $production = app(OpenGiInterchangeMessage::class)->build($quotation->fresh(), 'selected_insurer');
        $this->assertStringNotContainsString('<body>', $production['xml']);
        $this->assertStringNotContainsString('<NEGX', $production['xml']);
        $this->assertFalse(app(OpenGiFieldRegistry::class)->enabled('CF', 'body'));
        $this->assertFalse(app(OpenGiFieldRegistry::class)->enabled('NEGX', 'insurer'));

        $this->actingAs($manager)->post(route('quotations.open-gi-uat-preview', $quotation), [
            'comprehensive' => '1',
        ])->assertRedirect();
        $this->assertStringContainsString('<body>S4</body>', session('open_gi_uat')['xml']);
        $this->assertStringContainsString('<insurer>ERG</insurer>', session('open_gi_uat')['xml']);
        $this->actingAs($manager)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'opengi']))
            ->assertOk()
            ->assertSee('Matched')
            ->assertSee('provider list QR47 for this brand');

        $preview = OpenGiComprehensivePreview::query()->latest('created_at')->firstOrFail();
        $preview->update(['mapping_revision' => null]);
        $this->authorise();
        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public string $envelope = '';

            public function processMessage(string $envelope): string
            {
                $this->calls++;
                $this->envelope = $envelope;

                return (string) file_get_contents(base_path('tests/Fixtures/open-gi/process-message-confirmed.xml'));
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);

        $this->actingAs($manager)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'preview_id' => $preview->id,
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi_uat');
        $this->assertSame(0, $transport->calls);

        $this->actingAs($manager)->post(route('quotations.open-gi-uat-preview', $quotation), [
            'comprehensive' => '1',
            'exclude' => ['CF/body', 'NEGX/insurer'],
        ])->assertRedirect();
        $this->assertStringNotContainsString('<body>', session('open_gi_uat')['xml']);
        $this->assertStringNotContainsString('<insurer>', session('open_gi_uat')['xml']);
        $this->assertStringContainsString('<make>LEV C</make>', session('open_gi_uat')['xml']);

        $this->actingAs($manager)->post(route('quotations.open-gi-uat-preview', $quotation), [
            'comprehensive' => '1',
        ])->assertRedirect();
        $this->actingAs($manager)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'preview_id' => session('open_gi_comprehensive')['preview_id'],
            'confirmed' => '1',
        ])->assertRedirect();
        $this->assertSame(1, $transport->calls);
        $this->assertStringContainsString('<body>S4</body>', $transport->envelope);
        $this->assertStringContainsString('<insurer>ERG</insurer>', $transport->envelope);
        Http::assertNothingSent();
    }

    public function test_comprehensive_submission_sends_the_stored_preview_and_rejects_a_changed_quotation(): void
    {
        [, $quotation] = $this->taxiQuotation();
        $quotation->customer?->update([
            'phone' => '07700900123',
            'date_of_birth' => '1989-05-09',
        ]);
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'answers' => [
                    'vehicle' => ['registration' => 'LX17TXI', 'make' => 'LEV C'],
                    'about' => [
                        'address_line_1' => '25 St Andrews Road',
                        'postcode' => 'TQ4 6HA',
                    ],
                    'cover' => [
                        'ncb_years' => '5',
                        'inception_date' => '2026-12-01',
                    ],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
        $manager = User::factory()->create([
            'current_brand_id' => $quotation->brand_id,
            'status' => 'active',
        ]);
        $manager->brands()->attach($quotation->brand_id, ['is_default' => true]);
        $manager->roles()->attach(
            Role::query()->where('slug', 'manager')->firstOrFail()->id,
            ['brand_scope' => $quotation->brand_id],
        );
        $this->actingAs($manager)->post(route('quotations.open-gi-uat-preview', $quotation), [
            'comprehensive' => '1',
        ])->assertRedirect();
        $preview = OpenGiComprehensivePreview::query()->firstOrFail();
        $selection = InsurerQuoteSelection::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion?->id,
            'insurer_name' => 'Eridge',
            'annual_premium' => '1136.16',
            'snapshot' => ['quote_reference' => 'RIV-KEEP'],
            'selected_at' => now(),
        ]);
        $this->authorise();
        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public string $envelope = '';

            public function processMessage(string $envelope): string
            {
                $this->calls++;
                $this->envelope = $envelope;

                return (string) file_get_contents(base_path('tests/Fixtures/open-gi/process-message-confirmed.xml'));
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);

        $this->actingAs($manager)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'preview_id' => $preview->id,
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi_uat');
        $this->assertSame(0, $transport->calls);

        $selection->update(['superseded_at' => now()]);
        $preview->update([
            'xml' => str_replace('</CF>', '<sentinel>KEEP</sentinel></CF>', $preview->fresh()->xml),
        ]);
        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public string $envelope = '';

            public function processMessage(string $envelope): string
            {
                $this->calls++;
                $this->envelope = $envelope;

                return (string) file_get_contents(base_path('tests/Fixtures/open-gi/process-message-confirmed.xml'));
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);

        $this->actingAs($manager)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'preview_id' => $preview->id,
            'confirmed' => '1',
        ])->assertRedirect();

        $this->assertSame(1, $transport->calls);
        $this->assertStringContainsString('<sentinel>KEEP</sentinel>', $transport->envelope);
        $this->assertStringContainsString('<sentinel>KEEP</sentinel>', (string) OpenGiTransfer::query()->firstOrFail()->request_xml);

        $version = $quotation->fresh()->latestVersion;
        QuoteVersion::query()->create([
            'quotation_id' => $quotation->id,
            'version_number' => ((int) $version?->version_number) + 1,
            'status' => $version?->status,
            'proposal_data' => $version?->proposal_data,
            'created_by' => $manager->id,
        ]);
        $quotation->unsetRelation('latestVersion');

        $this->actingAs($manager)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'preview_id' => $preview->id,
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi_uat');
        $this->assertSame(1, $transport->calls);
        $this->assertSame(1, OpenGiTransfer::query()->count());
    }

    public function test_a_rejected_taxi_transfer_keeps_the_open_gi_reason_in_the_history(): void
    {
        [$agent, $quotation] = $this->taxiQuotation();
        $quotation->customer?->update([
            'phone' => '07700900123',
            'date_of_birth' => '1989-05-09',
        ]);
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'answers' => [
                    'vehicle' => ['registration' => 'LX17TXI'],
                    'about' => [
                        'address_line_1' => '25 St Andrews Road',
                        'postcode' => 'TQ4 6HA',
                    ],
                    'history' => ['inception_date' => '2026-12-01'],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
        $this->authorise();
        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public function processMessage(string $envelope): string
            {
                $this->calls++;

                return '<processMessageResponse><status>Failed</status><error>OICXS: Unable to find vt entry PC/ncb.type</error></processMessageResponse>';
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);

        $this->actingAs($agent)->post(route('quotations.open-gi-transfer', $quotation), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi');
        $this->actingAs($agent)->post(route('quotations.open-gi-transfer', $quotation), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi');

        $this->assertSame(2, $transport->calls);
        $this->assertSame(2, OpenGiTransfer::query()->count());
        $this->assertSame('failed', OpenGiTransfer::query()->latest()->firstOrFail()->state);

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'opengi']))
            ->assertOk()
            ->assertSee('Open GI did not accept the transfer.')
            ->assertSee('Unable to find vt entry PC/ncb.type')
            ->assertDontSee('test-licence-value');
        $this->assertNull($quotation->fresh()->provider_broker_reference);
        Http::assertNothingSent();
    }

    public function test_open_gi_licensing_authority_uses_the_qrca_code_and_leaves_the_nvt_code_unchanged(): void
    {
        [$agent, $quotation] = $this->taxiQuotation();
        $quotation->customer?->update([
            'phone' => '07700900123',
            'date_of_birth' => '1989-05-09',
        ]);
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'answers' => [
                    'vehicle' => ['registration' => 'LX17TXI'],
                    'about' => [
                        'address_line_1' => '25 St Andrews Road',
                        'postcode' => 'TQ4 6HA',
                        'gender' => 'Male',
                        'marital_status' => 'M',
                    ],
                    'use' => [
                        'licensing_authority' => '738',
                        'owner' => 'M',
                        'keeper' => 'P',
                    ],
                    'history' => [
                        'inception_date' => '2026-12-01',
                        'ncb_earned_on' => 'PH',
                        'ncb_protected' => 'yes',
                    ],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
        $this->nvtList('TaxiLicenceAuth', [
            ['code' => '738', 'description' => 'Torbay Council'],
        ]);
        $this->nvtList('Keeper', [
            ['code' => 'P', 'description' => 'Proposer/Policyholder'],
            ['code' => 'M', 'description' => 'Company'],
        ]);
        $this->nvtList('MaritalStatus', [
            ['code' => 'M', 'description' => 'Married'],
        ]);
        $this->nvtList('NCBType', [
            ['code' => 'PH', 'description' => 'Private hire'],
        ]);
        $this->openGiList($quotation, 'QRCA', [
            ['vt' => '317', 'code' => 'Tbay', 'description' => 'Torbay Borough Council, TQ1 3DR'],
            ['vt' => '10', 'code' => 'Aber', 'description' => 'Aberdeen City Council'],
        ]);
        $this->openGiList($quotation, 'UQR08', [
            ['vt' => '1', 'code' => 'P', 'description' => 'Proposer'],
            ['vt' => '2', 'code' => 'C', 'description' => 'Company'],
        ]);
        $this->openGiList($quotation, 'UQR25', [
            ['vt' => '1', 'code' => 'M', 'description' => 'Male'],
        ]);
        $this->openGiList($quotation, 'UQR17', [
            ['vt' => '1', 'code' => 'M', 'description' => 'Married'],
        ]);
        $this->openGiList($quotation, 'UQR44', [
            ['vt' => '4', 'code' => 'PH', 'description' => 'Private Hire'],
        ]);
        $this->openGiList($quotation, 'UQR19', [
            ['vt' => '1', 'code' => 'Y', 'description' => 'Yes'],
            ['vt' => '2', 'code' => 'N', 'description' => 'No'],
        ]);

        $preview = app(OpenGiInterchangeMessage::class)->build($quotation->fresh(), 'no_insurer');
        $xml = $preview['xml'];
        $nvt = app(NvtQuoteMapper::class)->map([
            'licensing_authority' => '738',
            'owner' => 'M',
            'keeper' => 'P',
            'marital_status' => 'M',
            'ncb_earned_on' => 'PH',
        ], null, null);

        $this->assertSame('738', $nvt['request']['Policies'][0]['TaxiLicenceAuthority']);
        $this->assertSame('M', $nvt['request']['Vehicles'][0]['Owner']);
        $this->assertSame('P', $nvt['request']['Vehicles'][0]['Keeper']);
        $this->assertSame('M', $nvt['request']['Drivers'][0]['Person']['MaritalStatus']);
        $this->assertSame('PH', $nvt['request']['Policies'][0]['NCBType']);
        $this->assertStringContainsString('<llauthority>Tbay</llauthority>', $xml);
        $this->assertStringNotContainsString('>738<', $xml);
        $this->assertStringContainsString('<owner>C</owner>', $xml);
        $this->assertStringNotContainsString('<owner>M</owner>', $xml);
        $this->assertStringContainsString('<keeper>P</keeper>', $xml);
        $this->assertStringContainsString('<sex>M</sex>', $xml);
        $this->assertStringContainsString('<MAR>M</MAR>', $xml);
        $this->assertStringContainsString('<ncb.type>PH</ncb.type>', $xml);
        $this->assertStringContainsString('<protected.bonus>Y</protected.bonus>', $xml);
        $this->assertStringContainsString('<branch>0</branch>', $xml);
        $this->assertNotContains('The selected licensing authority could not be matched to an Open GI licensing authority.', $preview['missing']);
        $this->assertTrue(collect($preview['notes'])->contains(fn (string $note): bool => str_contains($note, 'Tbay') && str_contains($note, '738')));

        $this->authorise();
        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public function processMessage(string $envelope): string
            {
                $this->calls++;

                return '<processMessageResponse><status>Failed</status><error>held</error></processMessageResponse>';
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);
        $this->actingAs($agent)->post(route('quotations.open-gi-transfer', $quotation), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi');

        $this->assertSame(1, $transport->calls);
        $this->assertStringContainsString('<llauthority>Tbay</llauthority>', (string) OpenGiTransfer::query()->value('request_xml'));
        $this->assertStringNotContainsString('738', (string) OpenGiTransfer::query()->value('request_xml'));
        Http::assertNothingSent();
    }

    public function test_an_unmatched_or_ambiguous_licensing_authority_is_not_sent(): void
    {
        [$agent, $quotation] = $this->taxiQuotation();
        $quotation->customer?->update([
            'phone' => '07700900123',
            'date_of_birth' => '1989-05-09',
        ]);
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'answers' => [
                    'vehicle' => ['registration' => 'LX17TXI'],
                    'about' => [
                        'address_line_1' => '25 St Andrews Road',
                        'postcode' => 'TQ4 6HA',
                    ],
                    'use' => ['licensing_authority' => '738'],
                    'history' => ['inception_date' => '2026-12-01'],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
        $this->nvtList('TaxiLicenceAuth', [
            ['code' => '738', 'description' => 'Torbay Council'],
        ]);

        $missing = app(OpenGiInterchangeMessage::class)->build($quotation->fresh(), 'no_insurer');

        $this->assertContains('The selected licensing authority could not be matched to an Open GI licensing authority.', $missing['missing']);
        $this->assertStringNotContainsString('<llauthority>', $missing['xml']);
        $this->assertStringNotContainsString('738', $missing['xml']);
        $this->assertTrue(collect($missing['notes'])->contains(fn (string $note): bool => str_contains($note, 'QRCA')));
        $this->assertTrue(collect($missing['fields'])->contains(
            fn (array $field): bool => $field['label'] === 'Licensing authority' && $field['result'] === 'Not matched',
        ));

        $this->authorise();
        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public function processMessage(string $envelope): string
            {
                $this->calls++;

                return '';
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);

        $this->actingAs($agent)->from(route('quotations.show', $quotation))
            ->followingRedirects()
            ->post(route('quotations.open-gi-transfer', $quotation), [
                'kind' => 'no_insurer',
                'confirmed' => '1',
            ])
            ->assertOk()
            ->assertSee('The selected licensing authority could not be matched to an Open GI licensing authority.')
            ->assertDontSee('vt : QRCA');

        $this->assertSame(0, $transport->calls);
        $this->assertSame(0, OpenGiTransfer::query()->count());

        $this->openGiList($quotation, 'QRCA', [
            ['vt' => '1', 'code' => 'AAA', 'description' => 'Torbay Council'],
            ['vt' => '2', 'code' => 'BBB', 'description' => 'Torbay council'],
        ]);
        $quotation->unsetRelation('latestVersion');
        $ambiguous = app(OpenGiInterchangeMessage::class)->build($quotation->fresh(), 'no_insurer');

        $this->assertContains('The selected licensing authority could not be matched to an Open GI licensing authority.', $ambiguous['missing']);
        $this->assertStringNotContainsString('<llauthority>', $ambiguous['xml']);
        $this->assertStringNotContainsString('AAA', $ambiguous['xml']);
        $this->assertStringNotContainsString('BBB', $ambiguous['xml']);
        $this->assertTrue(collect($ambiguous['notes'])->contains(fn (string $note): bool => str_contains($note, 'More than one QRCA description matched.')));
        Http::assertNothingSent();
    }

    public function test_riviera_taxi_confirms_branch_zero_without_replacing_a_branch_one_reference(): void
    {
        [$agent, $quotation] = $this->taxiQuotation();
        $quotation->customer?->update([
            'phone' => '07700900123',
            'date_of_birth' => '1989-05-09',
        ]);
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'answers' => [
                    'vehicle' => ['registration' => 'LX17TXI'],
                    'about' => [
                        'address_line_1' => '25 St Andrews Road',
                        'postcode' => 'TQ4 6HA',
                    ],
                    'history' => ['inception_date' => '2026-12-01'],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
        $this->authorise();

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('id="open-gi-send-dialog"', false)
            ->assertSee('Send to Broker')
            ->assertDontSee('Comprehensive Open GI UAT transfer')
            ->assertDontSee('Comprehensive Open GI transfer')
            ->assertSee('Open GI branch')
            ->assertSee('>0<', false)
            ->assertSee('Riviera')
            ->assertSee('Some risk and insurer details may need to be completed manually in Open GI. Your full quotation will remain saved in Eòlas.')
            ->assertSee('does not take payment or issue a policy')
            ->assertDontSee('P.PY/INSURER', false);

        $quotation->update(['provider_broker_reference' => 'DRJX001']);
        OpenGiTransfer::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion?->id,
            'kind' => 'no_insurer',
            'state' => 'confirmed',
            'broker_reference' => 'DRJX001',
            'request_xml' => '<branch>1</branch>',
            'message' => 'Prospect created',
            'initiated_by' => $agent->id,
        ]);
        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public function processMessage(string $envelope): string
            {
                $this->calls++;

                return '';
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);

        $this->actingAs($agent)->post(route('quotations.open-gi-transfer', $quotation), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi');

        $this->assertSame(0, $transport->calls);
        $this->assertSame(0, SimulatedPayment::query()->count());
        $this->assertSame('DRJX001', $quotation->fresh()->provider_broker_reference);
        $this->assertSame('<branch>1</branch>', OpenGiTransfer::query()->where('quotation_id', $quotation->id)->value('request_xml'));

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('data-copy="DRJX001"', false)
            ->assertSee('class="quote-broker-ref">DRJX001', false)
            ->assertSee('Copy Open GI reference — DRJX001', false)
            ->assertSee('View Open GI transfer')
            ->assertDontSee('id="open-gi-send-dialog"', false);
        Http::assertNothingSent();
    }

    public function test_open_gi_confirmation_is_required_and_both_forms_send_it(): void
    {
        [$agent, $quotation] = $this->taxiQuotation();
        $quotation->customer?->update([
            'phone' => '07700900123',
            'date_of_birth' => '1989-05-09',
        ]);
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'answers' => [
                    'vehicle' => ['registration' => 'LX17TXI'],
                    'about' => [
                        'address_line_1' => '25 St Andrews Road',
                        'postcode' => 'TQ4 6HA',
                    ],
                    'history' => ['inception_date' => '2026-12-01'],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
        $this->authorise();

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('id="open-gi-send-form"', false)
            ->assertSee('Send to Broker')
            ->assertSee('<button class="btn" type="button" data-open-gi-close>Cancel</button>', false);

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'opengi']))
            ->assertOk()
            ->assertSee('Prospect transfer')
            ->assertDontSee('name="confirmed" value="1"', false);

        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public function processMessage(string $envelope): string
            {
                $this->calls++;

                return (string) file_get_contents(base_path('tests/Fixtures/open-gi/process-message-confirmed.xml'));
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);

        $this->actingAs($agent)->from(route('quotations.show', $quotation))
            ->followingRedirects()
            ->post(route('quotations.open-gi-transfer', $quotation), [
                'kind' => 'no_insurer',
            ])
            ->assertOk()
            ->assertSee('data-open-gi-reopen', false)
            ->assertSee('Please confirm that you wish to send this prospect to Open GI.')
            ->assertDontSee('The confirmed field is required.')
            ->assertDontSee('Please check the form.');

        $this->assertSame(0, $transport->calls);
        $this->assertSame(0, OpenGiTransfer::query()->count());
        $this->assertNull($quotation->fresh()->provider_broker_reference);

        $this->actingAs($agent)->post(route('quotations.open-gi-transfer', $quotation), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertRedirect();

        $this->assertSame(1, $transport->calls);
        $this->assertSame('OGI-88421', $quotation->fresh()->provider_broker_reference);
        $this->assertSame(0, SimulatedPayment::query()->count());

        $this->actingAs($agent)->post(route('quotations.open-gi-transfer', $quotation), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertSessionHasErrors('open_gi');

        $this->assertSame(1, $transport->calls);
        $this->assertSame('OGI-88421', $quotation->fresh()->provider_broker_reference);
        Http::assertNothingSent();
    }

    public function test_the_normal_send_uses_the_comprehensive_transfer_and_flags_returned_charges(): void
    {
        [$agent, $quotation] = $this->taxiQuotation();
        $quotation->customer?->update([
            'phone' => '07700900123',
            'date_of_birth' => '1989-05-09',
        ]);
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'answers' => [
                    'vehicle' => [
                        'registration' => 'LO70MHN',
                        'make' => 'Mercedes-benz',
                        'model' => 'A 250 Amg Line E Auto Extra',
                        'body' => '4 Door Saloon',
                    ],
                    'about' => [
                        'address_line_1' => '25 St Andrews Road',
                        'city' => 'Paignton',
                        'postcode' => 'TQ4 6HA',
                    ],
                    'cover' => [
                        'ncb_years' => '5',
                        'inception_date' => '2026-12-02',
                        'kept_overnight' => '4',
                    ],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
        InsurerQuoteSelection::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion->id,
            'insurer_name' => 'Markerstudy',
            'annual_premium' => '2516.72',
            'snapshot' => [
                'total' => '2494.21',
                'gross_premium' => '2494.21',
                'quote_reference' => 'RIV-CBT34TRK0',
                'customer_total' => '2516.72',
                'broker_fee' => '22.51',
                'adjustment' => [
                    'broker_charge' => '22.00',
                    'commission_discount' => '400.00',
                    'customer_total' => '2516.72',
                ],
            ],
            'selected_at' => now(),
        ]);
        $this->nvtList('VehicleKeptNight', [
            ['code' => '4', 'description' => 'Driveway'],
        ]);
        $this->authorise();

        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public string $envelope = '';

            public function processMessage(string $envelope): string
            {
                $this->calls++;
                $this->envelope = $envelope;

                return (string) file_get_contents(base_path('tests/Fixtures/open-gi/process-message-drjx017.xml'));
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);

        $this->actingAs($agent)->post(route('quotations.open-gi-uat-preview', $quotation), [
            'comprehensive' => '1',
        ])->assertRedirect();

        $preview = session('open_gi_uat');
        $this->assertStringContainsString('<body>S</body>', $preview['xml']);
        $this->assertStringContainsString('<parking>d</parking>', $preview['xml']);
        $this->assertStringContainsString('<tran.type>New Business</tran.type>', $preview['xml']);
        $this->assertStringContainsString('<premium>2494.21</premium>', $preview['xml']);
        $this->assertStringContainsString('<tran.value>2494.21</tran.value>', $preview['xml']);
        $this->assertStringContainsString('<charge.amt>-400.00</charge.amt>', $preview['xml']);
        $this->assertStringNotContainsString('<broker.adj>', $preview['xml']);
        $this->assertStringNotContainsString('22.00', $preview['xml']);
        $this->assertStringContainsString('<tran.ref>RIV-CB</tran.ref>', $preview['xml']);
        $this->assertStringContainsString('<model>A 250 Amg Line E Aut</model>', $preview['xml']);
        $this->assertStringNotContainsString('<years.ncb>', $preview['xml']);
        $this->assertStringNotContainsString('<INSURER>', $preview['xml']);
        $this->assertStringNotContainsString('22.51', $preview['xml']);
        $this->assertStringNotContainsString('2516.72', $preview['xml']);

        $this->actingAs($agent)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'confirmed' => '1',
            'preview_id' => $preview['preview_id'],
        ])->assertRedirect();

        $quotation->refresh();
        $transfer = OpenGiTransfer::query()->firstOrFail();
        $this->assertSame(1, $transport->calls);
        $this->assertSame('confirmed', $transfer->state);
        $this->assertSame('DRJX017', $quotation->provider_broker_reference);
        $this->assertSame('DRJX017TX1', $quotation->provider_policy_reference);
        $this->assertStringContainsString('<body>S</body>', $transport->envelope);
        $this->assertStringContainsString('Open GI returned NEGX/charge.amt as 100.00. Eòlas submitted -400.00.', (string) $transfer->message);
        $this->assertStringContainsString('Open GI returned NEGX/broker.adj as 100.00. Eòlas did not submit that amount.', (string) $transfer->message);
        $this->assertStringContainsString('Open GI returned NEGX/net.premium as 2594.21. Eòlas did not submit that amount.', (string) $transfer->message);

        $this->actingAs($agent)->post(route('quotations.open-gi-uat-transfer', $quotation), [
            'confirmed' => '1',
            'preview_id' => $preview['preview_id'],
        ])->assertSessionHasErrors('open_gi_uat');
        $this->assertSame(1, $transport->calls);
        $this->assertSame('DRJX017', $quotation->fresh()->provider_broker_reference);
    }

    /**
     * @return array{0: User, 1: Quotation}
     */
    private function taxiQuotation(): array
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $agent->brands()->attach($brand->id, ['is_default' => true]);
        $agent->roles()->attach(
            Role::query()->where('slug', 'sales-agent')->firstOrFail()->id,
            ['brand_scope' => $brand->id],
        );
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'taxi')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'email' => 'joe.taxi@example.com',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('source', 'agent')->latest('created_at')->firstOrFail();

        return [$agent, $quotation->fresh()];
    }

    /**
     * @return array{0: User, 1: Quotation}
     */
    private function quotation(): array
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $agent->brands()->attach($brand->id, ['is_default' => true]);
        $agent->roles()->attach(
            Role::query()->where('slug', 'sales-agent')->firstOrFail()->id,
            ['brand_scope' => $brand->id],
        );
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Example',
            'email' => 'joe.interchange@example.com',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('source', 'agent')->latest('created_at')->firstOrFail();
        $quotation->customer?->update([
            'phone' => '01000900900',
            'date_of_birth' => '1980-04-02',
        ]);

        return [$agent, $quotation->fresh()];
    }

    private function risk(Quotation $quotation): void
    {
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'motor_risk' => [
                    'values' => [
                        'registration' => 'AB12 CDE',
                        'address_line_1' => '1 <Lane> & Co',
                        'city' => 'Test Town',
                        'postcode' => 'SW1A 1AA',
                        'date_of_birth' => '1980-04-02',
                        'inception_date' => '2026-12-01',
                        'annual_mileage' => '8000',
                        'sporting_profession' => 'Professional cyclist',
                        'make' => 'Ford',
                        'model' => 'Focus',
                    ],
                    'additional_drivers' => [
                        ['name' => 'Side Driver', 'first_name' => 'Side', 'surname' => 'Driver', 'date_of_birth' => '1990-01-01'],
                    ],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
    }

    /**
     * @param  list<array{vt: string, code: string, description: string, abi?: string}>  $values
     */
    private function openGiList(Quotation $quotation, string $name, array $values, ?Brand $brand = null): void
    {
        $list = HostedQuoteList::query()->create([
            'brand_id' => $brand?->id ?? $quotation->brand_id,
            'environment' => 'live',
            'ogi_product' => 'Motor',
            'country' => 'UK',
            'requestor_fingerprint' => 'test',
            'list_name' => $name,
            'field_path' => '',
            'fetch_status' => 'success',
            'source' => 'provider',
            'refreshed_at' => now(),
            'last_success_at' => now(),
        ]);

        foreach ($values as $value) {
            $list->values()->create([
                'abi_code' => '',
                'vt' => $value['vt'],
                'vt_code' => $value['code'],
                'vt_description' => $value['description'],
                'abi_description' => $value['abi'] ?? '',
                'status' => 'active',
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);
        }
    }

    /**
     * @param  list<array{code: string, description: string}>  $items
     */
    private function nvtList(string $type, array $items): void
    {
        Cache::put(app(NvtClient::class)->enumerationCacheKey($type), [
            'enumerations' => $items,
        ], now()->addHour());
    }

    private function authorise(): void
    {
        config([
            'integrations.providers.open_gi_interchange.enabled' => true,
            'integrations.providers.open_gi_interchange.transmit' => true,
            'integrations.providers.open_gi_interchange.wsdl' => 'https://127.0.0.1/OpenInterchange.wsdl',
            'integrations.providers.open_gi_interchange.policy_type_verified' => true,
            'integrations.providers.open_gi_interchange.licence_key' => 'test-licence-value',
            'integrations.providers.open_gi_interchange.mars_reference' => 'test-mars',
            'integrations.providers.open_gi_interchange.b_number' => 'test-b',
            'integrations.providers.open_gi_interchange.private_car_policy_type' => 'PC',
            'integrations.providers.open_gi_interchange.branch' => '1',
            'integrations.providers.open_gi_interchange.queue' => '1',
        ]);
    }
}
