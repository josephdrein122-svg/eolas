<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\InsurerQuoteOption;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Motor\MotorRiskXml;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InternalNewQuoteTest extends TestCase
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

    public function test_an_agent_can_start_a_taxi_quotation_save_it_and_keep_labelled_results(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $riviera);
        $reader = $this->staff('read-only', $riviera);

        $this->actingAs($reader)->get(route('quotations.new'))->assertForbidden();

        $this->actingAs($agent)->get(route('quotations.new'))
            ->assertOk()
            ->assertSee('New Quote')
            ->assertSee('Taxi')
            ->assertSee('Private Car');

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Pat',
            'last_name' => 'Example',
            'email' => 'pat.example@example.com',
        ])->assertRedirect();

        $car = Quotation::query()->where('source', 'agent')->whereHas('product', fn ($query) => $query->where('code', 'private_car'))->firstOrFail();
        $this->assertSame('RIV', $car->brand->code);
        $this->assertNull($car->latestVersion?->total);
        $this->assertFalse($car->latestVersion?->proposal_data['insurer_called']);

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'taxi')->firstOrFail()->id,
            'first_name' => 'Robin',
            'last_name' => 'Caller',
            'email' => 'robin.caller@example.com',
            'phone' => '01273000000',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('source', 'agent')->whereHas('product', fn ($query) => $query->where('code', 'taxi'))->firstOrFail();
        $this->assertSame('taxi', $quotation->product?->code);
        $this->assertSame(QuoteStatus::Draft, $quotation->status);
        $this->assertNull($quotation->latestVersion?->total);
        $this->assertFalse($quotation->latestVersion?->proposal_data['insurer_called']);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Robin Caller')
            ->assertSee('Edit risk')
            ->assertSee('step=customer', false)
            ->assertDontSee('Missing underwriting information')
            ->assertSee('Vehicle')
            ->assertSee('Quote history');

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'vehicle',
            'intent' => 'save',
            'risk' => ['make' => 'Ford', 'year' => '1800'],
        ])->assertSessionHasErrors('risk.year');

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'vehicle',
            'intent' => 'save',
            'risk' => ['make' => 'Ford', 'model' => 'Galaxy', 'year' => '2019'],
        ])->assertRedirect();

        $quotation->refresh();
        $this->assertSame('Ford', $quotation->latestVersion?->proposal_data['answers']['vehicle']['make']);
        $activity = Activity::withoutGlobalScopes()->where('subject_id', $quotation->id)->where('event', 'quote.draft_saved')->firstOrFail();
        $this->assertContains('make', $activity->properties['changed_fields']);
        $this->assertFalse($activity->properties['insurer_called']);

        Config::set('eolas.quote_fixtures', true);
        $this->actingAs($agent)->post(route('quotations.agent.fixtures', $quotation))->assertRedirect();
        $this->actingAs($agent)->post(route('quotations.agent.fixtures', $quotation))->assertRedirect();

        $this->assertSame(7, InsurerQuoteOption::query()->where('result_source', 'fixture')->count());
        $this->assertSame(1, InsurerQuoteOption::query()->where('outcome', InsurerOutcome::Quoted)->count());
        $this->assertSame(1, InsurerQuoteOption::query()->where('outcome', InsurerOutcome::TechnicalError)->count());
        $this->assertSame(1, InsurerQuoteOption::query()->where('outcome', InsurerOutcome::Timeout)->count());
        $declined = InsurerQuoteOption::query()->where('external_reference', 'FIXTURE-DECLINED-NO-REASON')->firstOrFail();
        $this->assertNull($declined->reason_text);
        $this->assertNull($quotation->fresh()->latestVersion?->total);

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('Test fixture')
            ->assertSee('Declined — no reason supplied by insurer.')
            ->assertSee('Test fixture decline: vehicle outside the sample appetite.')
            ->assertSee('timed out before an insurer decision')
            ->assertDontSee('response_data');

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'vehicle',
            'intent' => 'version',
            'risk' => ['make' => 'Volkswagen', 'model' => 'Galaxy', 'year' => '2019'],
        ])->assertRedirect();

        $quotation->refresh();
        $this->assertSame(2, $quotation->versions()->count());
        $this->assertSame(7, $quotation->versions()->where('version_number', 1)->firstOrFail()->options()->count());
        $this->assertSame(0, $quotation->latestVersion?->options()->count());
        $this->assertSame('Volkswagen', $quotation->latestVersion?->proposal_data['answers']['vehicle']['make']);
        $this->assertSame('Ford', $quotation->versions()->where('version_number', 1)->firstOrFail()->proposal_data['answers']['vehicle']['make']);

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('Earlier version only')
            ->assertSee('Version 1 — not current')
            ->assertSee('This version has no insurer results.')
            ->assertSee('Declined — no reason supplied by insurer.')
            ->assertSee('£1,257.00');
    }

    public function test_private_car_and_home_stay_inside_the_selected_broker(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $outsider = $this->staff('sales-agent', $riviera);

        $this->actingAs($agent)->get(route('quotations.new'))
            ->assertOk()
            ->assertSee('Private Car')
            ->assertDontSee('>Taxi<');

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Alexis',
            'last_name' => 'Sport',
            'email' => 'alexis.sport@example.com',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('source', 'agent')->firstOrFail();
        $driverPage = $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'driver']));
        $driverPage->assertOk();
        $driverHtml = (string) $driverPage->getContent();
        $employment = strpos($driverHtml, 'name="risk[employment_status]"');
        $occupation = strpos($driverHtml, 'name="risk[occupation]"');
        $sporting = strpos($driverHtml, 'name="risk[sporting_profession]"');
        $this->assertIsInt($employment);
        $this->assertIsInt($occupation);
        $this->assertIsInt($sporting);
        $this->assertLessThan($occupation, $employment);
        $this->assertLessThan($sporting, $occupation);

        $this->actingAs($outsider)->get(route('quotations.show', $quotation))->assertNotFound();
        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Specialist underwriting')
            ->assertSee('No quotation request is sent.');

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'driver',
            'intent' => 'save',
            'risk' => ['convictions' => 'yes'],
            'drivers' => [['name' => 'Sam Driver', 'date_of_birth' => '1991-02-02']],
        ])->assertRedirect();

        $quotation->refresh();
        $this->assertSame(QuoteStatus::Referred, $quotation->status);
        $this->assertNull($quotation->latestVersion?->proposal_data['motor_risk']['nvt_product']);
        $this->assertSame('Sam Driver', $quotation->latestVersion?->proposal_data['motor_risk']['additional_drivers'][0]['name']);

        $homeAgent = $this->staff('sales-agent', $riviera);
        $this->actingAs($homeAgent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'home')->firstOrFail()->id,
            'first_name' => 'Holly',
            'last_name' => 'House',
            'email' => 'holly.house@example.com',
        ])->assertRedirect();

        $home = Quotation::query()->where('source', 'agent')->where('product_id', Product::query()->where('code', 'home')->firstOrFail()->id)->firstOrFail();

        $this->actingAs($homeAgent)->get(route('quotations.show', $home))
            ->assertOk()
            ->assertSee('no HostedQuotes request is sent');

        $this->actingAs($homeAgent)->get(route('quotations.show', ['quotation' => $home, 'section' => 'property']))
            ->assertOk()
            ->assertSee('Risk address')
            ->assertSee('Property type')
            ->assertSee('Open GI rating is not connected');

        $this->actingAs($homeAgent)->put(route('quotations.agent.update', $home), [
            'section' => 'property',
            'intent' => 'save',
            'risk' => ['risk_address' => '1 Test Street, Brighton', 'property_type' => 'House'],
        ])->assertRedirect();

        $this->assertSame('House', $home->fresh()->latestVersion?->proposal_data['home_risk']['values']['property_type']);
        $this->assertFalse($home->fresh()->latestVersion?->proposal_data['home_risk']['rated']);
    }

    public function test_an_address_tab_does_not_load_provider_lists_and_a_driver_choice_keeps_saved_people(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Alexis',
            'last_name' => 'Sport',
            'email' => 'alexis.journey@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('source', 'agent')->firstOrFail();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'address']))
            ->assertOk()
            ->assertSee('External Quote')
            ->assertDontSee('vtDescription')
            ->assertDontSee('These descriptions come from the retrieved Open GI list');
        $listQueries = array_filter(
            DB::getQueryLog(),
            fn (array $query): bool => str_contains($query['query'], 'hosted_quote_values') || str_contains($query['query'], 'underwriter_contacts'),
        );
        $this->assertSame([], $listQueries);

        DB::flushQueryLog();
        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'address']), [
            'X-Eolas-Fragment' => 'quote',
        ])->assertOk()
            ->assertSee('data-quote-workspace', false)
            ->assertSee('data-address-lookup', false)
            ->assertSee('Search address')
            ->assertDontSee('Open menu');
        $fragmentQueries = array_filter(
            DB::getQueryLog(),
            fn (array $query): bool => str_contains($query['query'], 'hosted_quote_values') || str_contains($query['query'], 'underwriter_contacts'),
        );
        $this->assertSame([], $fragmentQueries);

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'driver',
            'intent' => 'save',
            'additional_driver_choice' => 'yes',
            'drivers' => [
                ['first_name' => 'Sam', 'surname' => 'Driver', 'date_of_birth' => '1991-02-02'],
            ],
        ])->assertRedirect();
        $quotation->refresh();
        $this->assertSame('Sam Driver', $quotation->latestVersion?->proposal_data['motor_risk']['additional_drivers'][0]['name']);
        $this->assertSame('yes', $quotation->latestVersion?->proposal_data['motor_risk']['additional_driver_choice']);

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'driver',
            'intent' => 'save',
            'additional_driver_choice' => 'no',
        ])->assertRedirect();
        $quotation->refresh();
        $this->assertSame('Sam Driver', $quotation->latestVersion?->proposal_data['motor_risk']['additional_drivers'][0]['name']);
        $this->assertSame('no', $quotation->latestVersion?->proposal_data['motor_risk']['additional_driver_choice']);

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('Get insurer quotes')
            ->assertSee('NVT Private Car product code is not confirmed')
            ->assertSee('Taxi product TX is not used');
    }

    public function test_guided_continue_saves_the_vehicle_and_keeps_an_earlier_usage_answer(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'email' => 'casey.driver@example.com',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('source', 'agent')->firstOrFail();
        $version = $quotation->latestVersion;
        $proposal = $version->proposal_data ?? [];
        $proposal['motor_risk'] = [
            'product' => 'private_car',
            'values' => [
                'usage' => 'social',
                'vehicle_lookup_snapshot' => '{"make":"MERCEDES-BENZ","abi_code":"stored-for-the-quote"}',
            ],
            'selections' => [],
            'additional_drivers' => [],
        ];
        $version->proposal_data = $proposal;
        $version->save();

        $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'vehicle',
        ]))->assertOk()
            ->assertDontSee('name="risk[usage]"', false)
            ->assertSee('An earlier vehicle-usage answer is kept');

        $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'driver',
        ]))->assertOk()->assertSee('Employment status')->assertSee('Is this occupation full time?')->assertDontSee('Industry is kept on the quotation')->assertDontSee('quote-jumps');

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'vehicle',
            'journey' => 'guided',
            'next' => 'address',
            'intent' => 'continue',
            'risk' => ['fuel' => 'not-a-fuel'],
        ], ['X-Eolas-Fragment' => 'quote'])
            ->assertOk()
            ->assertSee('The selected risk.fuel is invalid.')
            ->assertSee('step=vehicle');

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'vehicle',
            'journey' => 'guided',
            'next' => 'address',
            'intent' => 'continue',
            'risk' => [
                'vehicle_entry' => 'lookup',
                'vehicle_details_source' => 'lookup',
                'vehicle_lookup_snapshot' => '{"make":"MERCEDES-BENZ","abi_code":"stored-for-the-quote"}',
                'registration' => 'lo70mhn',
                'make' => 'MC',
                'model' => 'A 250 Amg Line E Auto',
                'year' => '2020',
                'engine_size' => '1332',
                'fuel' => 'petrol',
                'vehicle_value' => '20000',
                'commuting' => 'N',
                'personal_business' => 'N',
                'employer_business' => 'N',
                'another_business' => 'N',
                'carriage_of_goods' => 'N',
                'extended_use' => 'N',
                'annual_mileage' => '10000',
            ],
        ], ['X-Eolas-Fragment' => 'quote'])
            ->assertOk()
            ->assertSee('Address')
            ->assertSee('Draft saved. No insurer was contacted.');

        $quotation->refresh();
        $values = $quotation->latestVersion?->proposal_data['motor_risk']['values'] ?? [];
        $this->assertSame('social', $values['usage']);
        $this->assertSame('lo70mhn', $values['registration']);
        $this->assertSame('{"make":"MERCEDES-BENZ","abi_code":"stored-for-the-quote"}', $values['vehicle_lookup_snapshot']);
        $this->assertSame(1, $quotation->versions()->count());

        $usage = [
            'commuting' => 'N',
            'personal_business' => 'N',
            'employer_business' => 'N',
            'another_business' => 'N',
            'carriage_of_goods' => 'N',
            'extended_use' => 'N',
        ];
        $agreed = app(MotorRiskXml::class)->build(['usage' => 'social', ...$usage]);
        $conflict = app(MotorRiskXml::class)->build(['usage' => 'social', ...$usage, 'commuting' => 'Y']);

        $this->assertFalse(collect($agreed['blockers'])->contains(fn (string $blocker): bool => str_contains($blocker, 'vehicle-usage')));
        $this->assertTrue(collect($conflict['blockers'])->contains(fn (string $blocker): bool => str_contains($blocker, 'does not match the six usage questions')));
        $industry = app(MotorRiskXml::class)->build(['industry' => 'office services', 'usage' => 'social', ...$usage]);
        $this->assertFalse(collect($industry['blockers'])->contains(fn (string $blocker): bool => str_contains($blocker, 'Industry')));
        $this->assertStringNotContainsString('<Industry', $industry['xml'] ?? '');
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
