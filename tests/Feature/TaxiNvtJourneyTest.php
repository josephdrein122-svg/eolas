<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Product;
use App\Models\Quotation;
use App\Services\Commercial\BrandProductChannels;
use App\Services\Quotes\RatingReadiness;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TaxiNvtJourneyTest extends TestCase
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
    }

    public function test_the_taxi_form_keeps_lookup_and_coded_lists_mocked_while_nvt_is_disabled(): void
    {
        $this->get(route('quote.product', 'taxi'))
            ->assertOk()
            ->assertDontSee('ABI vehicle code')
            ->assertSee('Search registration')
            ->assertSee('I don\'t know the registration', false)
            ->assertSee('Vehicle lookup is switched off');

        $this->postJson(route('quote.taxi.vehicle'), ['registration' => 'TX12 ABC'])
            ->assertOk()
            ->assertJsonPath('labelled_mock', true)
            ->assertJsonPath('called', false)
            ->assertJsonPath('vehicle', null)
            ->assertJsonPath('message', 'Vehicle lookup is switched off, so no vehicle record was retrieved. Enter the details yourself.');

        $this->postJson(route('quote.taxi.licensing'))
            ->assertOk()
            ->assertJsonPath('labelled_mock', true)
            ->assertJsonPath('options', []);

        Http::assertNothingSent();
    }

    public function test_a_vehicle_older_than_thirty_years_and_a_missing_qualification_are_rejected(): void
    {
        $this->post(route('quote.product.store', 'taxi'), $this->vehicle(1990))
            ->assertSessionHasErrors('year');

        $quotation = $this->start($this->vehicle(2021));
        $token = $this->tokenFrom($quotation);

        $this->post(route('quote.resume.update', $token), $this->cover())->assertRedirect();
        $this->get(route('quote.resume', $token))
            ->assertOk()
            ->assertSee('Search address')
            ->assertSee('Enter address manually')
            ->assertSee('data-address-field', false);
        $this->post(route('quote.resume.update', $token), $this->about())->assertRedirect();
        $this->post(route('quote.resume.update', $token), [
            'direction' => 'next',
            'licence_date' => '2010-01-01',
            'licence_type' => 'Full UK',
            'qualifications' => 'yes',
        ])->assertSessionHasErrors('qualification_details');
    }

    public function test_an_enabled_cover_step_uses_returned_enumeration_and_licensing_options(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.endpoints.uat.enumeration' => 'https://nvt.test/getEnumerationAPI',
        ]);
        Http::fake([
            'https://nvt.test/getEnumerationAPI' => function (Request $request) {
                if ($request['Type'] === 'TaxiLicenceAuth') {
                    return Http::response([
                        'ok' => true,
                        'enumerations' => [
                            ['DE_SHOW' => 'Y', 'DE_SEQ' => 1, 'DE_CODE' => 'BTN', 'DE_DESC' => 'Brighton and Hove'],
                        ],
                    ]);
                }

                return Http::response([
                    'ok' => true,
                    'enumerations' => [
                        ['DE_SHOW' => 'Y', 'DE_SEQ' => 1, 'DE_CODE' => 'COMP', 'DE_DESC' => 'Comprehensive cover'],
                    ],
                ]);
            },
        ]);

        $quotation = $this->start($this->vehicle(2021));

        $this->get(route('quote.resume', $this->tokenFrom($quotation)))
            ->assertOk()
            ->assertSee('Comprehensive cover')
            ->assertSee('Brighton and Hove');
    }

    public function test_the_same_completed_taxi_answers_are_quoted_once_and_every_result_is_kept(): void
    {
        $quotation = $this->start($this->vehicle(2021));
        $token = $this->tokenFrom($quotation);
        $this->post(route('quote.resume.update', $token), $this->cover())->assertRedirect();
        $this->post(route('quote.resume.update', $token), $this->about())->assertRedirect();
        $this->post(route('quote.resume.update', $token), [
            'direction' => 'next',
            'licence_date' => '2010-01-01',
            'licence_type' => 'F',
            'licence_number' => 'PATEL123456AB1CD',
            'qualifications' => 'no',
        ])->assertRedirect();
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.sources.full_quote' => 'FQT',
            'integrations.providers.nvt.intermediary' => 'riviera-test',
            'integrations.providers.nvt.quote_authorised' => true,
            'integrations.providers.nvt.endpoints.uat.quote' => 'https://nvt.test/NewBusinessQuote',
        ]);
        app(BrandProductChannels::class)->store(
            Brand::query()->where('code', 'RIV')->firstOrFail(),
            Product::query()->where('code', 'taxi')->firstOrFail(),
            [
                'public_quote' => true,
                'internal_agent' => true,
                'rating_enabled' => true,
                'provider' => 'NVT',
                'branch' => 'Brighton',
                'scheme' => 'Taxi',
                'product_code' => 'TX',
                'insurer_panel' => 'NVT panel',
                'intermediary' => 'riviera-test',
                'credentials_reference' => 'nvt-uat',
                'distribution_channel' => 'both',
                'environment' => 'uat',
                'effective_from' => now()->subDay()->toDateString(),
                'effective_until' => now()->addYear()->toDateString(),
                'instructions' => 'Confirmed Taxi product TX.',
            ],
        );
        Http::fake([
            'https://nvt.test/NewBusinessQuote' => Http::response([
                'Content' => ['Quotes' => [
                    ['Quote' => ['Insurer' => 'North', 'Premium' => '900.00', 'Status' => 'complete', 'Reference' => 'N-1', 'SchemeName' => 'Scheme A', 'VoluntaryExcess' => '250.00', 'PolicyExcess' => '400.00']],
                    ['Quote' => ['Insurer' => 'South', 'Premium' => '700.00', 'Status' => 'referred', 'Reference' => 'S-1', 'SchemeName' => 'Scheme B']],
                    ['Quote' => ['Insurer' => 'East', 'Premium' => '0', 'Status' => 'declined', 'Reference' => 'E-1']],
                ]],
            ], 200),
        ]);

        $history = [
            'direction' => 'next',
            'accidents' => 'no',
            'convictions' => 'no',
            'claims' => 'no',
            'medical_conditions' => 'no',
            'insurance_refused' => 'no',
            'insurance_cancelled' => 'no',
        ];
        $this->post(route('quote.resume.update', $token), $history)->assertRedirect();
        $this->post(route('quote.resume.update', $token), ['direction' => 'previous'])->assertRedirect();
        $this->post(route('quote.resume.update', $token), $history)->assertRedirect();

        Http::assertNothingSent();
        $notice = (string) ($quotation->fresh()->latestVersion?->proposal_data['rating_notice'] ?? '');
        $this->assertStringContainsString('Missing underwriting information', $notice);
        $this->get(route('quote.resume', $token))
            ->assertOk()
            ->assertSee('Missing underwriting information')
            ->assertDontSee('North')
            ->assertDontSee('Insurer reference N-1');
        $assessment = app(RatingReadiness::class)->assess($quotation->fresh());
        $this->assertStringContainsString('no confirmed NVT code', implode(' ', $assessment['missing']));
    }

    public function test_a_confirmed_vehicle_lookup_fills_preferred_and_fallback_fields(): void
    {
        config([
            'integrations.providers.nvt.vehicle_lookup_enabled' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.intermediary' => 'riviera',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/getDVLAAPI',
        ]);
        Http::fake([
            'https://nvt.test/getDVLAAPI' => Http::response([
                'Status' => 'Success',
                'Content' => ['DLVAResult' => [
                    'Vehicle' => ['Make' => 'Ford'],
                    'FullResponse' => json_encode([
                        'DataItems' => [
                            'VehicleRegistration' => [
                                'Make' => 'Ignored',
                                'Model' => 'Galaxy',
                                'FuelType' => 'Diesel',
                                'TransmissionType' => 'Manual',
                                'YearOfManufacture' => '2021',
                                'EngineCapacity' => '1997',
                                'Colour' => 'Blue',
                                'WheelPlan' => '2 AXLE RIGID BODY',
                            ],
                            'VehicleHistory' => ['ColourChangeDetails' => ['CurrentColour' => 'Red']],
                        ],
                    ]),
                ]],
            ]),
        ]);

        $this->postJson(route('quote.taxi.vehicle'), ['registration' => 'tx12 abc'])
            ->assertOk()
            ->assertJsonPath('vehicle.registration', 'TX12ABC')
            ->assertJsonPath('vehicle.make', 'Ford')
            ->assertJsonPath('vehicle.model', 'Galaxy')
            ->assertJsonPath('vehicle.year', '2021')
            ->assertJsonPath('vehicle.fuel', 'Diesel')
            ->assertJsonPath('vehicle.colour', 'Blue')
            ->assertJsonPath('vehicle.wheel_plan', '2 AXLE RIGID BODY')
            ->assertJsonPath('vehicle.abi_code', null);

        $this->assertFalse((bool) config('integrations.providers.nvt.enabled'));
        Http::assertSentCount(1);
    }

    public function test_an_old_vehicle_and_a_response_without_details_are_not_filled_in(): void
    {
        config([
            'integrations.providers.nvt.vehicle_lookup_enabled' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/getDVLAAPI',
        ]);
        Http::fake([
            'https://nvt.test/getDVLAAPI' => Http::response([
                'Status' => 'Success',
                'Content' => ['DLVAResult' => ['Vehicle' => ['YearOfRegistration' => '1990', 'Make' => 'Ford']]],
            ]),
        ]);

        $this->postJson(route('quote.taxi.vehicle'), ['registration' => 'OLD1'])
            ->assertOk()
            ->assertJsonPath('vehicle', null)
            ->assertJsonPath('message', 'The vehicle cannot be more than 30 years old.');
    }

    public function test_a_malformed_vehicle_response_does_not_fill_the_form(): void
    {
        config([
            'integrations.providers.nvt.vehicle_lookup_enabled' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/getDVLAAPI',
        ]);
        Http::fake([
            'https://nvt.test/getDVLAAPI' => Http::response(['Status' => 'Success', 'Content' => ['DLVAResult' => ['FullResponse' => '{']]]),
        ]);

        $this->postJson(route('quote.taxi.vehicle'), ['registration' => 'BAD1'])
            ->assertOk()
            ->assertJsonPath('vehicle', null)
            ->assertJsonPath('message', 'No vehicle details were returned.');

        Http::fake([
            'https://nvt.test/getDVLAAPI' => Http::response([
                'Status' => 'Success',
                'Content' => ['DLVAResult' => ['Vehicle' => ['ABICode' => '00000000']]],
            ]),
        ]);

        $this->postJson(route('quote.taxi.vehicle'), ['registration' => 'ZZ99ZZZ'])
            ->assertOk()
            ->assertJsonPath('vehicle', null)
            ->assertJsonPath('message', 'No vehicle details were returned.');
    }

    public function test_a_customer_can_confirm_a_lookup_or_enter_the_vehicle_manually(): void
    {
        $manual = $this->vehicle(2021);
        unset($manual['registration']);
        $manual['vehicle_entry'] = 'manual';
        $manual['vehicle_details_source'] = 'manual';

        $quotation = $this->start($manual)->load('latestVersion');
        $answers = $quotation->latestVersion->proposal_data['answers']['vehicle'];

        $this->assertSame('manual', $answers['vehicle_entry']);
        $this->assertArrayNotHasKey('registration', $answers);

        $confirmed = $this->vehicle(2021);
        $confirmed['vehicle_entry'] = 'lookup';
        $confirmed['vehicle_details_source'] = 'corrected';
        $confirmed['vehicle_lookup_snapshot'] = '{"make":"Ford"}';
        $confirmed['colour'] = 'Blue';
        $confirmed['wheel_plan'] = '2 AXLE RIGID BODY';
        $this->post(route('quote.product.store', 'taxi'), $confirmed)->assertRedirect();

        $saved = Quotation::query()->with('latestVersion')->get()->first(
            fn (Quotation $item): bool => ($item->latestVersion->proposal_data['answers']['vehicle']['vehicle_details_source'] ?? null) === 'corrected',
        );
        $confirmedAnswers = $saved?->latestVersion->proposal_data['answers']['vehicle'] ?? [];

        $this->assertSame('lookup', $confirmedAnswers['vehicle_entry']);
        $this->assertSame('Blue', $confirmedAnswers['colour']);
        $this->assertSame('{"make":"Ford"}', $confirmedAnswers['vehicle_lookup_snapshot']);
    }

    /**
     * @return array<string, mixed>
     */
    private function vehicle(int $year): array
    {
        return [
            'registration' => 'TX12 ABC',
            'make' => 'Ford',
            'model' => 'Galaxy',
            'year' => $year,
            'engine_size' => 1997,
            'fuel' => 'Diesel',
            'transmission' => 'Manual',
            'estimated_value' => '12000',
            'seats' => 6,
            'imported' => 'no',
            'right_hand_drive' => 'yes',
            'abi_code' => '12345678',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cover(): array
    {
        return [
            'direction' => 'next',
            'cover_required' => 'Comprehensive',
            'usage' => 'PH',
            'ncb_years' => 3,
            'ncb_protected' => 'no',
            'ncb_earned_on' => 'PC',
            'keeper' => 'Proposer',
            'licensing_authority' => 'Brighton',
            'annual_mileage' => 35000,
            'private_mileage' => 5000,
            'business_mileage' => 30000,
            'kept_overnight' => 'Driveway',
            'kept_day' => 'Depot',
            'owner' => 'Proposer',
            'voluntary_excess' => '250',
            'inception_date' => '2026-12-01',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function about(): array
    {
        return [
            'direction' => 'next',
            'first_name' => 'Sam',
            'last_name' => 'Patel',
            'gender' => 'Male',
            'phone' => '01273000002',
            'email' => 'sam.taxi@example.com',
            'date_of_birth' => '1988-02-02',
            'address_line_1' => '1 Station Road',
            'address_line_2' => 'Brighton',
            'city' => 'East Sussex',
            'postcode' => 'BN1 3AA',
            'marital_status' => 'Single',
            'occupation' => 'TD',
            'title' => 'Mr',
            'resident_date' => '2000-01-01',
            'occupation_code' => 'TX1',
            'employment_code' => '999',
            'legal_type' => '008',
        ];
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function start(array $answers): Quotation
    {
        $this->post(route('quote.product.store', 'taxi'), $answers)->assertRedirect();

        return Quotation::query()->firstOrFail();
    }

    private function tokenFrom(Quotation $quotation): string
    {
        $token = substr(hash('sha256', $quotation->id), 0, 40);
        $quotation->resume_token_hash = hash('sha256', $token);
        $quotation->save();

        return $token;
    }
}
