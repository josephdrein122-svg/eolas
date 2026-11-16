<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\IntegrationAuditEvent;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Motor\MotorQuotePreparation;
use App\Services\Motor\MotorRiskRecorder;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\VehicleCatalogue;
use Tests\TestCase;

class OpenGiVehicleSelectionTest extends TestCase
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

        $xsd = resource_path('schemas/open-gi/HostedQuoteRiskMotor.xsd');

        config([
            'integrations.providers.hosted_quotes.external_calls_authorised' => false,
            'integrations.providers.hosted_quotes.accounts.riviera_group.requestor_id' => 'REQ-RIV',
            'integrations.providers.hosted_quotes.accounts.riviera_group.broker_reference' => 'OGI001',
            'integrations.providers.hosted_quotes.motor_xsd' => is_file($xsd) ? $xsd : '',
            'integrations.private_car.all_sport.rating_provider' => 'open_gi',
            'integrations.private_car.all_sport.vehicle_provider' => 'open_gi',
            'integrations.private_car.brands.HBR.rating_provider' => 'open_gi',
            'integrations.private_car.brands.HBR.vehicle_provider' => 'open_gi',
            'integrations.private_car.brands.HBR.rating_enabled' => true,
        ]);
        VehicleCatalogue::store();
    }

    public function test_an_agent_confirms_one_open_gi_specification_and_a_changed_vehicle_clears_it(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $outsider = $this->staff('sales-agent', $riviera);
        $quotation = $this->quotation($agent, $allSport);
        $snapshot = $quotation->latestVersion?->proposal_data['motor_risk']['values']['vehicle_lookup_snapshot'];

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'vehicle']))
            ->assertOk()
            ->assertSee('data-vehicle-state="awaiting"', false)
            ->assertSee('Confirm the matching specification')
            ->assertSee('id="open-gi-vehicle-specification"', false)
            ->assertSee('These specifications contradict the registration lookup')
            ->assertDontSee('/quote/taxi/vehicle-lookup', false)
            ->assertSee('/private-car-vehicle', false)
            ->assertDontSee('The registration lookup returned 32133641')
            ->assertSee('value="29803026"', false)
            ->assertSee('value="29803025"', false)
            ->assertDontSee('32133999', false)
            ->assertDontSee('value="29803026" checked', false)
            ->assertDontSee('value="29803025" checked', false);

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('Edit vehicle')
            ->assertDontSee('value="29803026"', false);

        $this->actingAs($outsider)->post(route('quotations.agent.vehicle-specification', $quotation), [
            'identifier' => '29803026',
        ])->assertNotFound();

        $this->actingAs($agent)->post(route('quotations.agent.vehicle-specification', $quotation), [
            'identifier' => '99999999',
            'journey' => 'guided',
            'step' => 'review',
        ], ['X-Eolas-Fragment' => 'quote'])
            ->assertOk()
            ->assertSee('Choose one of the Open GI specifications for this vehicle.');

        $blocked = $this->quotation($agent, $allSport);
        $blockedRisk = [
            'registration' => 'LO70MHN',
            'make' => 'MC',
            'model' => 'A 250 AMG Line E Auto',
            'year' => '2020',
            'engine_size' => '1332',
            'fuel' => 'petrol',
            'vehicle_entry' => 'lookup',
            'vehicle_details_source' => 'lookup',
            'vehicle_lookup_snapshot' => $snapshot,
        ];
        $this->actingAs($agent)->put(route('quotations.agent.update', $blocked), [
            'section' => 'vehicle',
            'journey' => 'guided',
            'next' => 'address',
            'intent' => 'save',
            'risk' => $blockedRisk,
        ], ['X-Eolas-Fragment' => 'quote'])
            ->assertOk()
            ->assertSee('Draft saved. No insurer was contacted.');

        $this->actingAs($agent)->put(route('quotations.agent.update', $blocked), [
            'section' => 'vehicle',
            'journey' => 'guided',
            'next' => 'address',
            'intent' => 'continue',
            'risk' => $blockedRisk,
        ], ['X-Eolas-Fragment' => 'quote'])
            ->assertOk()
            ->assertSee('Confirm the Open GI vehicle specification before continuing')
            ->assertSee('step=vehicle', false);

        $this->actingAs($agent)
            ->from(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->post(route('quotations.agent.vehicle-specification', $quotation), [
                'identifier' => '29803025',
                'journey' => 'guided',
                'step' => 'review',
            ])->assertSessionHasErrors('identifier');
        $this->assertArrayNotHasKey('open_gi_vehicle', $quotation->fresh()->latestVersion?->proposal_data ?? []);

        $this->actingAs($agent)
            ->from(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->post(route('quotations.agent.vehicle-specification', $quotation), [
                'identifier' => '29803026',
                'journey' => 'guided',
                'step' => 'review',
            ])->assertRedirect(route('quotations.show', [
                'quotation' => $quotation,
                'journey' => 'guided',
                'step' => 'vehicle',
            ]));

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'vehicle']))
            ->assertOk()
            ->assertSee('Vehicle confirmed')
            ->assertSee('Saloon');

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('Saloon')
            ->assertSee('Edit vehicle');

        $quotation->refresh();
        $proposal = $quotation->latestVersion?->proposal_data;
        $this->assertSame('32133641', $proposal['open_gi_vehicle']['abi_code']);
        $this->assertSame('29803026', $proposal['open_gi_vehicle']['identifier']);
        $this->assertSame('A250E', $proposal['open_gi_vehicle']['model_family']);
        $this->assertSame('MERCEDES-BENZ', $proposal['open_gi_vehicle']['make']);
        $this->assertSame($agent->id, $proposal['open_gi_vehicle']['confirmed_by']);
        $this->assertNotEmpty($proposal['open_gi_vehicle']['confirmed_at']);
        $this->assertSame($snapshot, $proposal['motor_risk']['values']['vehicle_lookup_snapshot']);

        $prepared = app(MotorQuotePreparation::class)->prepare($quotation);
        $this->assertStringContainsString('<ABICode>32133641</ABICode>', $prepared['xml']);
        $this->assertStringContainsString('<Doors>4</Doors>', $prepared['xml']);
        $this->assertStringContainsString('<Seats>5</Seats>', $prepared['xml']);
        $this->assertStringNotContainsString('<ABICode>29803025</ABICode>', $prepared['xml']);
        $this->assertStringNotContainsString('<ABICode>32133640</ABICode>', $prepared['xml']);

        if (is_file(resource_path('schemas/open-gi/HostedQuoteRiskMotor.xsd'))) {
            $this->assertTrue($prepared['schema_valid']);
        }

        $values = $proposal['motor_risk']['values'];
        $values['engine_size'] = '1991';
        app(MotorRiskRecorder::class)->save($quotation, $values, [], 'no');
        $quotation->refresh();
        $this->assertArrayNotHasKey('open_gi_vehicle', $quotation->latestVersion?->proposal_data ?? []);
        $cleared = app(MotorQuotePreparation::class)->prepare($quotation);
        $this->assertStringNotContainsString('<ABICode>', $cleared['xml']);
        $this->assertTrue(collect($cleared['blockers'])->contains(fn (string $blocker): bool => str_contains($blocker, '3011')));
        $this->assertSame(0, IntegrationAuditEvent::query()->where('operation', 'getQuote')->count());
        $this->assertSame('5', $proposal['motor_risk']['values']['seats']);
        $this->assertSame('HBR', $quotation->brand?->code);
    }

    public function test_the_registration_card_stays_hidden_until_a_lookup_returns_a_vehicle(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $email = 'empty.vehicle.'.str()->random(8).'@example.com';
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'email' => $email,
        ])->assertRedirect();
        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', $email))->firstOrFail();

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'vehicle']))
            ->assertOk()
            ->assertSee('data-vehicle-state="empty"', false)
            ->assertSee('Overnight postcode')
            ->assertDontSee('data-vehicle-state="awaiting"', false)
            ->assertDontSee('data-vehicle-state="confirmed"', false);

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'driver']))
            ->assertOk()
            ->assertSee('Licence held for')
            ->assertSee('UK residency period')
            ->assertSee('>Gender<', false)
            ->assertSee('Licence country')
            ->assertSee('This choice is not available until the insurer list is configured.');

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'cover']))
            ->assertOk()
            ->assertSee('Vehicles in the household');
    }

    private function quotation(User $user, Brand $brand): Quotation
    {
        $email = 'vehicle.'.str()->random(8).'@example.com';
        $this->actingAs($user)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'email' => $email,
        ])->assertRedirect();
        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', $email))->firstOrFail();
        $quotation->latestVersion?->update(['proposal_data' => $this->proposal()]);
        $quotation->unsetRelation('latestVersion');

        return $quotation;
    }

    /**
     * @return array<string, mixed>
     */
    private function proposal(): array
    {
        return [
            'motor_risk' => [
                'values' => [
                    'registration' => 'LO70MHN',
                    'make' => 'MC',
                    'model' => 'A 250 AMG Line E Auto',
                    'year' => '2020',
                    'engine_size' => '1332',
                    'fuel' => '002',
                    'postcode' => 'WR2 6NJ',
                    'address_line_1' => '1 Example Street',
                    'city' => 'Worcester',
                    'date_of_birth' => '1966-05-01',
                    'licence_date' => '1994-09-01',
                    'sporting_profession' => 'No',
                    'inception_date' => '2026-12-01',
                    'private_mileage' => '8000',
                    'business_mileage' => '0',
                    'vehicle_lookup_snapshot' => json_encode([
                        'registration' => 'LO70MHN',
                        'make' => 'Mercedes-Benz',
                        'model' => 'A 250 AMG Line E Auto',
                        'year' => '2020',
                        'engine_size' => '1332',
                        'fuel' => 'Petrol',
                        'transmission' => 'Automatic',
                        'seats' => '5',
                        'doors' => '4',
                        'body' => '4 Door Saloon',
                        'abi_code' => '32133641',
                        'colour' => 'GREY',
                    ]),
                ],
                'selections' => [
                    'make' => ['provider_code' => true, 'vt_code' => 'MC', 'vt_description' => 'MERCEDES-BENZ', 'label' => 'MERCEDES-BENZ', 'abi_code' => ''],
                    'fuel' => ['provider_code' => true, 'abi_code' => '002', 'vt_code' => 'P', 'vt_description' => 'Petrol', 'abi_description' => 'Petrol', 'label' => 'Petrol'],
                    'owner' => ['provider_code' => true, 'abi_code' => '1', 'vt_code' => '1'],
                    'keeper' => ['provider_code' => true, 'abi_code' => '1', 'vt_code' => '1'],
                    'overnight_parking' => ['provider_code' => true, 'abi_code' => '4', 'vt_code' => '4'],
                    'occupation' => ['provider_code' => true, 'abi_code' => 'A01', 'vt_code' => 'A01'],
                    'employment_status' => ['provider_code' => true, 'abi_code' => 'E', 'vt_code' => 'E'],
                    'marital_status' => ['provider_code' => true, 'abi_code' => 'M', 'vt_code' => 'M'],
                    'licence_type' => ['provider_code' => true, 'abi_code' => 'F', 'vt_code' => 'F'],
                    'cover_type' => ['provider_code' => true, 'abi_code' => '01', 'vt_code' => '01'],
                    'vehicle_modified' => ['provider_code' => true, 'abi_code' => 'N', 'vt_code' => 'N'],
                    'convictions' => ['provider_code' => true, 'abi_code' => 'N', 'vt_code' => 'N'],
                    'claims' => ['provider_code' => true, 'abi_code' => 'N', 'vt_code' => 'N'],
                    'insurance_refused' => ['provider_code' => true, 'abi_code' => 'N', 'vt_code' => 'N'],
                    'insurance_cancelled' => ['provider_code' => true, 'abi_code' => 'N', 'vt_code' => 'N'],
                    'permitted_drivers' => ['provider_code' => true, 'abi_code' => '1', 'vt_code' => '1'],
                    'commuting' => ['provider_code' => true, 'abi_code' => 'N', 'vt_code' => 'N'],
                    'personal_business' => ['provider_code' => true, 'abi_code' => 'N', 'vt_code' => 'N'],
                    'employer_business' => ['provider_code' => true, 'abi_code' => 'N', 'vt_code' => 'N'],
                    'another_business' => ['provider_code' => true, 'abi_code' => 'N', 'vt_code' => 'N'],
                    'carriage_of_goods' => ['provider_code' => true, 'abi_code' => 'N', 'vt_code' => 'N'],
                    'extended_use' => ['provider_code' => true, 'abi_code' => 'N', 'vt_code' => 'N'],
                ],
                'additional_drivers' => [],
                'additional_driver_choice' => 'no',
            ],
        ];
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
