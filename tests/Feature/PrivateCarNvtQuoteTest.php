<?php

namespace Tests\Feature;

use App\Integrations\HostedQuotes\HostedQuotesTransport;
use App\Integrations\Nvt\NvtClient;
use App\Integrations\Nvt\NvtQuoteMapper;
use App\Integrations\Nvt\PrivateCarNvtLists;
use App\Integrations\Nvt\PrivateCarNvtMapper;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\ActivityRecorder;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class PrivateCarNvtQuoteTest extends TestCase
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

        $this->app->instance(HostedQuotesTransport::class, new class implements HostedQuotesTransport
        {
            public function call(string $operation, array $parameters): string
            {
                throw new RuntimeException('Open GI was called during an NVT Private Car action.');
            }
        });
    }

    public function test_registration_lookup_stores_the_nvt_abi_and_does_not_call_open_gi(): void
    {
        config([
            'integrations.providers.nvt.vehicle_lookup_enabled' => true,
            'integrations.providers.nvt.username' => 'nvt-user',
            'integrations.providers.nvt.password' => 'nvt-secret',
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/vehicle',
        ]);
        Http::fake([
            'https://nvt.test/vehicle' => Http::response([
                'Status' => 'Success',
                'Content' => ['DVLAResult' => ['Vehicle' => [
                    'Make' => 'Mercedes-Benz',
                    'Model' => 'A Class',
                    'FuelType' => 'Petrol',
                    'Transmission' => 'Automatic',
                    'YearOfRegistration' => '2020',
                    'EngineSize' => '1332',
                    'ABICode' => '32133641',
                    'BodyType' => 'Saloon',
                    'Doors' => '4',
                    'Seats' => '5',
                    'Imported' => 'N',
                    'LHD' => 'N',
                    'VehicleClass' => 'Car',
                ]]],
            ]),
        ]);
        $quotation = $this->quotation();
        $admin = $this->staff('super-administrator', Brand::query()->where('code', 'HBR')->firstOrFail());

        $this->actingAs($admin)->postJson(route('quotations.agent.private-car-vehicle', $quotation), [
            'registration' => 'AB12 CDE',
        ])->assertOk()
            ->assertJsonPath('nvt_abi', '32133641');

        $stored = $quotation->fresh()->latestVersion?->proposal_data ?? [];
        $this->assertSame('', $stored['motor_risk']['values']['vehicle_details_source'] ?? null);
        $this->assertSame('nvt', $stored['nvt_vehicle']['source'] ?? null);
        $this->assertSame('32133641', $stored['nvt_vehicle']['abi_code'] ?? null);
        $this->assertSame('4', $stored['nvt_vehicle']['doors'] ?? null);
        $this->assertSame('5', $stored['nvt_vehicle']['seats'] ?? null);
        $this->assertSame('N', $stored['nvt_vehicle']['imported'] ?? null);
        $this->assertSame('N', $stored['nvt_vehicle']['left_hand_drive'] ?? null);
        $this->assertSame('petrol', $stored['motor_risk']['values']['fuel'] ?? null);
        $this->assertArrayNotHasKey('open_gi_vehicle', $stored);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://nvt.test/vehicle');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'NewBusinessQuote'));
    }

    public function test_get_quote_explains_the_missing_private_car_product_and_does_not_send_taxi(): void
    {
        $quotation = $this->quotation();
        $admin = $this->staff('super-administrator', Brand::query()->where('code', 'HBR')->firstOrFail());

        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('NVT Private Car product code is not confirmed')
            ->assertSee('Taxi product TX is not used')
            ->assertSee('product not selected', false)
            ->assertSee('type="button" disabled>Get insurer quotes', false)
            ->assertDontSee('data-wait="Requesting insurer prices"', false)
            ->assertDontSee('Identify with Open GI')
            ->assertDontSee('Open GI Motor has no industry list');

        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'NVT Private Car product code is not confirmed')
                && str_contains($status, 'Taxi product TX is not used'));

        Http::assertNothingSent();
        $this->assertSame([], $quotation->fresh()->latestVersion?->options?->all() ?? []);
        $activity = Activity::query()->where('event', 'quote.rating_blocked')->first();
        $this->assertNotNull($activity);
        $this->assertSame('NVT Private Car rating unavailable', $activity->description);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $activity->description));
        $this->assertFalse($activity->properties['called'] ?? true);
        $this->assertSame('nvt', $activity->properties['provider'] ?? null);
        $this->assertSame('private_car', $activity->properties['product'] ?? null);
        $this->assertTrue(collect($activity->properties['reasons'] ?? [])->contains(
            fn (mixed $reason): bool => is_string($reason) && str_contains($reason, 'product code is not confirmed'),
        ));
    }

    public function test_a_long_activity_description_is_kept_in_properties(): void
    {
        $quotation = $this->quotation();
        $detail = str_repeat('NVT Private Car product code is not confirmed. ', 12);

        app(ActivityRecorder::class)->record($quotation, 'quote.rating_blocked', $detail, $quotation->customer_id, [
            'called' => false,
            'provider' => 'nvt',
            'product' => 'private_car',
        ]);

        $activity = Activity::query()->where('event', 'quote.rating_blocked')->first();
        $this->assertNotNull($activity);
        $this->assertSame('The full activity text is stored in properties.', $activity->description);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $activity->description));
        $this->assertSame($detail, $activity->properties['detail'] ?? null);
    }

    public function test_a_confirmed_product_waits_for_nvt_codes_before_it_sends(): void
    {
        $this->activate();
        $quotation = $this->quotation();
        $admin = $this->staff('super-administrator', Brand::query()->where('code', 'HBR')->firstOrFail());

        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Occupation has no confirmed NVT code')
                && str_contains($status, 'No request was sent'));

        Http::assertNothingSent();
    }

    public function test_a_confirmed_private_car_request_stores_the_nvt_premium(): void
    {
        $this->activate();
        Http::fake([
            'https://nvt.test/NewBusinessQuote' => Http::response([
                'Content' => ['Quotes' => [[
                    'Quote' => [
                        'Insurer' => 'Example Insurer',
                        'Premium' => '480.00',
                        'Status' => 'complete',
                        'SchemeName' => 'Private Scheme',
                        'IPT' => '57.60',
                        'PolicyExcess' => '250.00',
                        'Fees' => '12.00',
                        'Reference' => 'NVT-PC-1',
                    ],
                ]]],
            ]),
        ]);
        $quotation = $this->quotation();
        $this->complete($quotation);
        $admin = $this->staff('super-administrator', Brand::query()->where('code', 'HBR')->firstOrFail());

        $this->actingAs($admin)->post(route('quotations.agent.motor-quote', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'NVT returned these Private Car insurer results')
                && str_contains($status, 'Sporting profession is stored'));

        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return $request->url() === 'https://nvt.test/NewBusinessQuote'
                && ($body['Product'] ?? null) === 'CONFIRMED-PRIVATE'
                && ($body['Vehicles'][0]['VehicleType'] ?? null) === 'CONFIRMED-TYPE'
                && ($body['Vehicles'][0]['VehicleABI'] ?? null) === '32133641'
                && ($body['Vehicles'][0]['Seats'] ?? null) === '5'
                && ($body['Vehicles'][0]['Import'] ?? null) === 'N'
                && ($body['Vehicles'][0]['LeftHandDrive'] ?? null) === 'N'
                && ($body['Source'] ?? null) === 'PCS'
                && ($body['Product'] ?? null) !== 'TX'
                && ! array_key_exists('TaxiLicenceAuthority', $body['Policies'][0] ?? [])
                && ! str_contains($request->body(), 'football');
        });

        $option = $quotation->fresh()->latestVersion?->options()->first();
        $this->assertSame('nvt', $option?->provider);
        $this->assertSame('480.00', $option?->gross_premium);
        $this->assertSame('57.60', $option?->ipt);
        $this->assertSame('NVT-PC-1', $option?->external_reference);
        $this->assertTrue($option?->response_data['customer_visible'] ?? false);
        $this->actingAs($admin)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']))
            ->assertOk()
            ->assertSee('Example Insurer')
            ->assertSee('NVT UAT — Private Car')
            ->assertSee('£480.00')
            ->assertDontSee('Open GI UAT — Diagnostic Rating');
    }

    public function test_a_private_car_quote_uses_the_g2i_endpoint_and_parses_the_insurer_premium(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.private_car.activated' => true,
            'integrations.providers.nvt.private_car.product_code' => 'MV',
            'integrations.providers.nvt.private_car.vehicle_type' => 'PC',
            'integrations.providers.nvt.private_car.source' => 'GCTM',
            'integrations.providers.nvt.private_car.quote_url' => 'https://g2i.test/NewBusinessQuote',
            'integrations.providers.nvt.private_car.username' => 'g2i-user',
            'integrations.providers.nvt.private_car.password' => 'g2i-secret',
            'integrations.providers.nvt.endpoints.uat.quote' => 'https://riviera.test/NewBusinessQuote',
        ]);
        Http::fake([
            'https://g2i.test/NewBusinessQuote' => Http::response([
                'Status' => 'Success',
                'TransactionID' => '99',
                'Content' => [
                    'QuoteID' => 'Q-1',
                    'Quotes' => [[
                        'Quote' => [
                            'Insurer' => 'Example Insurer',
                            'SchemeName' => 'Private Car',
                            'Status' => 'complete',
                            'Premium' => '480.00',
                            'Reference' => 'REF-1',
                            'StatusMessage' => '',
                        ],
                    ]],
                ],
            ]),
        ]);

        $result = app(NvtClient::class)->privateCarQuote([
            'Product' => 'MV',
            'Vehicles' => [['VehicleType' => 'PC']],
        ]);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://g2i.test/NewBusinessQuote');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'riviera'));
        $this->assertTrue($result['called']);
        $this->assertSame('Example Insurer', $result['quotes'][0]['insurer']);
        $this->assertSame('480.00', $result['quotes'][0]['premium']);
        $this->assertSame('Q-1', $result['quotes'][0]['nvt_quote_id']);
        $this->assertSame('99', $result['quotes'][0]['transaction_id']);
        $this->assertSame('REF-1', $result['quotes'][0]['quote_id']);
    }

    public function test_the_taxi_mapper_still_uses_product_tx(): void
    {
        $mapped = app(NvtQuoteMapper::class)->map(['registration' => 'AB12CDE'], 'QTE-TAXI', 'FQT');

        $this->assertSame('TX', $mapped['request']['Product'] ?? null);
        $this->assertSame('TX', $mapped['request']['Vehicles'][0]['VehicleType'] ?? null);
        $this->assertArrayNotHasKey('Intermediary', $mapped['request']);
    }

    public function test_stored_mv_codes_are_accepted_and_answers_match_mv_descriptions(): void
    {
        config([
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.private_car.activated' => true,
            'integrations.providers.nvt.private_car.product_code' => 'MV',
            'integrations.providers.nvt.private_car.vehicle_type' => 'PC',
            'integrations.providers.nvt.private_car.source' => 'GCTM',
            'integrations.providers.nvt.private_car.intermediary' => 'G2I',
            'integrations.providers.nvt.private_car.enumerations' => [
                'CoverType' => [
                    ['code' => '1', 'description' => 'Comprehensive'],
                ],
                'Usage' => [
                    ['code' => 'SDPC', 'description' => 'Social, domestic and pleasure including commuting'],
                ],
                'LicenceType' => [
                    ['code' => 'F', 'description' => 'Full'],
                ],
                'MainOccupation' => [
                    ['code' => '543', 'description' => 'Footballer'],
                ],
                'MainEmployment' => [
                    ['code' => '361', 'description' => 'Employed'],
                ],
                'Owner' => [
                    ['code' => 'P', 'description' => 'Proposer'],
                ],
                'Keeper' => [
                    ['code' => 'P', 'description' => 'Proposer'],
                ],
            ],
        ]);

        $this->assertSame([], app(PrivateCarNvtMapper::class)->configurationGaps());

        $mapped = app(PrivateCarNvtMapper::class)->map([
            'quote_reference' => 'QTE-ASI-000099',
            'postcode' => 'BN1 1AA',
            'address_line_1' => '1 Test Street',
            'city' => 'Brighton',
            'email' => 'driver@example.com',
            'phone' => '01273000000',
            'first_name' => 'Alex',
            'last_name' => 'Morgan',
            'date_of_birth' => '1990-01-01',
            'licence_date' => '2010-01-01',
            'inception_date' => '2026-12-01',
            'ncb_years' => 2,
            'ncb_protected' => 'no',
            'voluntary_excess' => 250,
            'annual_mileage' => 8000,
            'vehicle_value' => 5000,
            'year' => 2018,
            'registration' => 'AB12CDE',
            'nvt_abi_code' => '32133641',
            'abi_source' => 'nvt',
            'cover_type' => 'comprehensive',
            'usage' => 'commuting',
            'licence_type' => 'full',
            'occupation' => '543',
            'employment_status' => 'employed',
            'owner' => 'policyholder',
            'keeper' => 'policyholder',
            'claims' => 'no',
            'convictions' => 'no',
            'additional_driver_choice' => 'no',
        ]);

        $request = $mapped['request'];
        $this->assertSame('MV', $request['Product']);
        $this->assertSame('PC', $request['Vehicles'][0]['VehicleType']);
        $this->assertSame('GCTM', $request['Source']);
        $this->assertSame('G2I', $request['Intermediary']);
        $this->assertSame('1', $request['Policies'][0]['CoverType']);
        $this->assertSame('SDPC', $request['Policies'][0]['PolicyUsages'][0]['Usage']);
        $this->assertSame('F', $request['Drivers'][0]['LicenceType']);
        $this->assertSame('P', $request['Drivers'][0]['RelationshipToProposer']);
        $this->assertSame('543', $request['Drivers'][0]['Person']['MainOccupation']);
        $this->assertSame('361', $request['Drivers'][0]['Person']['MainEmployment']);
        $this->assertSame('P', $request['Vehicles'][0]['Owner']);
        $this->assertSame('P', $request['Vehicles'][0]['Keeper']);
        $this->assertSame('N', $request['Policies'][0]['NCBProtected']);
        $this->assertTrue(array_is_list($request['Drivers']));
        $this->assertSame('1', $request['Drivers'][0]['DriverID']);
        $this->assertSame('Y', $request['Drivers'][0]['MainUser']);
        $this->assertArrayNotHasKey('DriverID', $request['Policies'][0]['PolicyUsages'][0]);
        $this->assertSame('Alex', $request['Policyholder']['Forename']);
        $this->assertSame('1 Test Street', $request['Contact']['Address1']);
        $this->assertNotSame('NVT-TEST-20261112', $request['ExternalReference']);
        $this->assertNotSame('NVT-UAT-TEST', $request['ExternalCustomerRef']);

        $rejected = app(PrivateCarNvtLists::class)->apply([
            'nvt_cover_code' => 'TX',
            'cover_type' => 'comprehensive',
        ]);
        $this->assertSame('1', $rejected['nvt_cover_code']);

        config(['integrations.providers.nvt.private_car.enumerations.LicenceType' => [
            ['code' => 'A', 'description' => 'Full UK - Automatic'],
            ['code' => 'F', 'description' => 'Full UK - Manual'],
        ]]);

        $fullLicence = app(PrivateCarNvtLists::class)->apply([
            'licence_label' => 'Full',
            'licence_type' => 'F',
            'transmission' => 'Automatic',
        ]);
        $automaticLicence = app(PrivateCarNvtLists::class)->apply([
            'licence_label' => 'Full UK - Automatic',
            'transmission' => 'Manual',
        ]);

        $this->assertSame('F', $fullLicence['nvt_licence_code']);
        $this->assertSame('A', $automaticLicence['nvt_licence_code']);
    }

    private function activate(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'nvt-user',
            'integrations.providers.nvt.password' => 'nvt-secret',
            'integrations.providers.nvt.endpoints.uat.quote' => 'https://nvt.test/NewBusinessQuote',
            'integrations.providers.nvt.private_car.activated' => true,
            'integrations.providers.nvt.private_car.enabled' => true,
            'integrations.providers.nvt.private_car.product_code' => 'CONFIRMED-PRIVATE',
            'integrations.providers.nvt.private_car.vehicle_type' => 'CONFIRMED-TYPE',
            'integrations.providers.nvt.private_car.source' => 'PCS',
        ]);
    }

    private function quotation(): Quotation
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'email' => 'casey.driver@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'casey.driver@example.com'))->firstOrFail();
        $quotation->customer?->update(['phone' => '07700900123']);

        return $quotation->fresh();
    }

    private function complete(Quotation $quotation): void
    {
        $version = $quotation->latestVersion;
        $proposal = is_array($version?->proposal_data) ? $version->proposal_data : [];
        $proposal['motor_risk']['values'] = [
            'registration' => 'AB12CDE',
            'vehicle_details_source' => 'lookup',
            'make' => 'Mercedes-Benz',
            'model' => 'A Class',
            'year' => '2020',
            'engine_size' => '1332',
            'fuel' => 'petrol',
            'vehicle_value' => '20000',
            'postcode' => 'WR2 6NJ',
            'address_line_1' => '1 Example Street',
            'city' => 'Worcester',
            'date_of_birth' => '1989-05-09',
            'licence_date' => '2010-01-01',
            'inception_date' => '2026-11-30',
            'voluntary_excess' => '100',
            'private_mileage' => '10000',
            'annual_mileage' => '10000',
            'ncb_years' => '7',
            'claims' => 'N',
            'convictions' => 'N',
            'sporting_profession' => 'football',
            'occupation' => '225',
        ];
        $proposal['motor_risk']['additional_driver_choice'] = 'no';
        $proposal['motor_risk']['selections'] = [
            'occupation' => ['nvt_code' => 'OFFICE'],
            'employment_status' => ['nvt_code' => 'EMPLOYED'],
            'cover_type' => ['nvt_code' => 'COMP'],
            'licence_type' => ['nvt_code' => 'FULL'],
            'usage' => ['nvt_code' => 'SDP'],
        ];
        $proposal['nvt_vehicle'] = [
            'provider' => 'nvt',
            'source' => 'nvt',
            'abi_code' => '32133641',
            'seats' => '5',
            'imported' => 'N',
            'left_hand_drive' => 'N',
        ];
        $version?->update(['proposal_data' => $proposal]);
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
