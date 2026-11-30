<?php

namespace Tests\Feature;

use App\Enums\CustomerStatus;
use App\Enums\CustomerType;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class QuoteJourneyPhase6Test extends TestCase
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

        Config::set('integrations.providers.nvt.vehicle_lookup_enabled', false);
        Config::set('integrations.providers.nvt.quote_authorised', false);
    }

    public function test_new_quote_searches_customers_for_the_current_broker_only(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $riviera);
        $reader = $this->staff('read-only', $riviera);
        $own = $this->customer($riviera, 'Robin Caller', 'robin.caller.phase6@example.com', 'CUS-RIV-PHASE6', 'BN99 9ZZ');
        $other = $this->customer($allSport, 'Robin Otherbrand', 'robin.other.phase6@example.com', 'CUS-HBR-PHASE6', 'BN99 9ZZ');

        $this->actingAs($reader)->get(route('quotations.customers.search', ['q' => 'Robin']))->assertForbidden();

        $this->actingAs($agent)->get(route('quotations.new'))
            ->assertOk()
            ->assertSee('data-customer-search', false)
            ->assertSee('data-searchable', false)
            ->assertSee('data-wait="Starting the quotation"', false)
            ->assertSeeInOrder(['Taxi — rating switched off', 'Courier', 'Private Car'])
            ->assertDontSee('Home — provider not configured')
            ->assertDontSee('GAP')
            ->assertDontSee('Wedding')
            ->assertDontSee('Commercial')
            ->assertDontSee('robin.caller.phase6@example.com');

        $this->actingAs($agent)->getJson(route('quotations.customers.search', ['q' => 'Rob']))
            ->assertOk()
            ->assertJson(['customers' => [], 'message' => 'Type at least four characters.']);

        $this->actingAs($agent)->getJson(route('quotations.customers.search', ['q' => 'Robin']))
            ->assertOk()
            ->assertJsonFragment(['id' => $own->id, 'name' => 'Robin Caller', 'email' => 'robin.caller.phase6@example.com'])
            ->assertJsonMissing(['id' => $other->id])
            ->assertJsonMissing(['email' => 'robin.other.phase6@example.com']);

        $this->actingAs($agent)->getJson(route('quotations.customers.search', ['q' => 'BN99']))
            ->assertOk()
            ->assertJsonFragment(['id' => $own->id])
            ->assertJsonMissing(['id' => $other->id]);

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'taxi')->firstOrFail()->id,
            'customer_id' => $other->id,
            'first_name' => 'Nope',
            'last_name' => 'Nope',
            'email' => 'nope.phase6@example.com',
        ])->assertNotFound();
    }

    public function test_internal_taxi_and_home_use_shared_questions_and_keep_versions(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $riviera);

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'taxi')->firstOrFail()->id,
            'first_name' => 'Terry',
            'last_name' => 'Taxi',
            'email' => 'terry.taxi.phase6@example.com',
        ])->assertRedirect();

        $taxi = Quotation::query()->where('source', 'agent')->firstOrFail();

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $taxi, 'section' => 'vehicle']))
            ->assertOk()
            ->assertSee('Search registration')
            ->assertSee('data-vehicle-search', false)
            ->assertSee('data-vehicle-technical="1"', false)
            ->assertSee('name="risk[abi_code]"', false)
            ->assertSee('data-wait="Saving the quotation"', false);

        $customerPage = $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $taxi, 'journey' => 'guided', 'step' => 'customer']));
        $customerPage->assertOk()
            ->assertSee('name="title"', false)
            ->assertSee('<option value="Mr"', false);

        $coverPage = $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $taxi, 'section' => 'cover']));
        $coverPage->assertOk()
            ->assertSee('journey-steps', false)
            ->assertSee('quote-dock', false)
            ->assertSee('data-searchable', false)
            ->assertSee('Where is the vehicle kept during the day?')
            ->assertSee('Where is the vehicle kept overnight?')
            ->assertSee('Local licensing authority')
            ->assertSee('data-show-unless-values="SDP,SDPC"', false);
        $coverHtml = $coverPage->getContent();
        $this->assertLessThan(strpos($coverHtml, 'name="risk[business_mileage]"'), strpos($coverHtml, 'Private mileage'));

        $aboutPage = $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $taxi, 'section' => 'about']));
        $aboutPage->assertOk()
            ->assertSee('Search address')
            ->assertSee('Occupation')
            ->assertSee('UK resident since birth?')
            ->assertDontSee('name="risk[title]"', false)
            ->assertDontSee('name="risk[first_name]"', false)
            ->assertDontSee('name="risk[phone]"', false);
        $aboutHtml = $aboutPage->getContent();
        $this->assertLessThan(strpos($aboutHtml, 'name="risk[occupation_code]"'), strpos($aboutHtml, 'name="risk[occupation]"'));

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $taxi, 'journey' => 'guided', 'step' => 'convictions']))
            ->assertOk()
            ->assertDontSee('name="risk[convictions_details]"', false);

        $this->actingAs($agent)->postJson(route('quote.taxi.vehicle'), ['registration' => 'AB12 CDE'])
            ->assertOk()
            ->assertJson(['called' => false, 'vehicle' => null])
            ->assertJsonFragment(['message' => 'Vehicle lookup is switched off, so no vehicle record was retrieved. Enter the details yourself.']);

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'home')->firstOrFail()->id,
            'first_name' => 'Holly',
            'last_name' => 'House',
            'email' => 'holly.phase6@example.com',
        ])->assertRedirect();

        $home = Quotation::query()->where('source', 'agent')->where('product_id', Product::query()->where('code', 'home')->firstOrFail()->id)->firstOrFail();

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $home, 'section' => 'property']))
            ->assertOk()
            ->assertSee('Risk address')
            ->assertSee('Property type')
            ->assertSee('Roof construction')
            ->assertSee('Search address')
            ->assertSee('Open GI rating is not connected');

        $this->actingAs($agent)->put(route('quotations.agent.update', $home), [
            'section' => 'property',
            'intent' => 'save',
            'risk' => [
                'risk_address' => '1 Test Street, Brighton',
                'property_type' => 'House',
                'postcode' => 'BN1 1AA',
                'ownership' => 'owned',
                'bedrooms' => '3',
            ],
        ])->assertRedirect();

        $this->actingAs($agent)->put(route('quotations.agent.update', $home), [
            'section' => 'property',
            'intent' => 'version',
            'risk' => ['property_type' => 'Flat'],
        ])->assertRedirect();

        $home->refresh();
        $first = $home->versions()->where('version_number', 1)->firstOrFail();
        $second = $home->versions()->where('version_number', 2)->firstOrFail();

        $this->assertSame('House', $first->proposal_data['home_risk']['values']['property_type']);
        $this->assertSame('Flat', $second->proposal_data['home_risk']['values']['property_type']);
        $this->assertSame('BN1 1AA', $second->proposal_data['home_risk']['values']['postcode']);
        $this->assertFalse($second->proposal_data['home_risk']['rated']);
        $this->assertNull($second->total);
    }

    public function test_public_private_car_and_home_journeys_save_without_a_premium(): void
    {
        $this->get('/car')->assertNotFound();
        $this->get(route('quote.product', 'private_car'))->assertNotFound();

        $this->get(route('quote.all-sport.home'))
            ->assertOk()
            ->assertSee('A live insurer price is not shown')
            ->assertSee('Start a Private Car quotation')
            ->assertDontSee('£');

        $this->get(route('quote.all-sport.private-car'))
            ->assertOk()
            ->assertSee('All Sport')
            ->assertSee('Where is the vehicle kept during the day?')
            ->assertSee('Overnight parking')
            ->assertSee('Search uses NVT for the vehicle details')
            ->assertDontSee('/quote/taxi/vehicle-lookup', false)
            ->assertSee('No premium is calculated');

        $start = $this->post(route('quote.all-sport.private-car.store'), [
            'registration' => 'AB12CDE',
            'make' => 'Ford',
            'model' => 'Focus',
        ]);
        $start->assertRedirect();
        $carToken = basename((string) $start->headers->get('Location'));

        $allSportQuote = Quotation::withoutGlobalScopes()->where('resume_token_hash', hash('sha256', $carToken))->firstOrFail();
        $this->assertSame('HBR', $allSportQuote->brand->code);
        $this->assertNull($allSportQuote->latestVersion?->total);
        $this->assertNull($allSportQuote->latestVersion?->proposal_data['motor_risk']['nvt_product']);
        $this->assertSame('AB12CDE', $allSportQuote->latestVersion?->proposal_data['motor_risk']['values']['registration']);

        $this->get(route('quote.home'))
            ->assertOk()
            ->assertSee('Private Car Insurance')
            ->assertSee('Start car quote')
            ->assertSee('Taxi Insurance')
            ->assertSee('Start taxi quote')
            ->assertDontSee('Continue without a price')
            ->assertDontSee('Home Insurance');

        $this->get(route('quote.riviera.private-car'))
            ->assertOk()
            ->assertSee('Riviera')
            ->assertSee('Who is the registered owner?')
            ->assertSee('Where is the vehicle kept during the day?')
            ->assertSee('No premium is calculated');

        $rivieraStart = $this->post(route('quote.riviera.private-car.store'), [
            'registration' => 'RV12CAR',
            'make' => 'Ford',
            'model' => 'Focus',
        ]);
        $rivieraStart->assertRedirect();
        $rivieraToken = basename((string) $rivieraStart->headers->get('Location'));
        $rivieraQuote = Quotation::withoutGlobalScopes()->where('resume_token_hash', hash('sha256', $rivieraToken))->firstOrFail();
        $this->assertSame('RIV', $rivieraQuote->brand->code);
        $this->assertNull($rivieraQuote->latestVersion?->total);

        $this->get(route('quote.product', 'home'))
            ->assertOk()
            ->assertSee('Roof construction')
            ->assertSee('Search address')
            ->assertSee('Open GI rating is not connected')
            ->assertSee('no premium is calculated');

        $homeStart = $this->post(route('quote.product.store', 'home'), [
            'postcode' => 'BN1 1AA',
            'address_line_1' => '1 Test Street',
            'city' => 'Brighton',
            'property_type' => 'House',
            'ownership' => 'owned',
            'occupancy' => 'owner',
        ]);
        $homeStart->assertRedirect();
        $token = basename((string) $homeStart->headers->get('Location'));

        $this->post(route('quote.resume.update', $token), [
            'buildings_cover' => 'yes',
            'contents_cover' => 'yes',
        ])->assertRedirect();

        $this->post(route('quote.resume.update', $token), [
            'claims' => 'no',
            'flood' => 'no',
            'subsidence' => 'no',
            'inception_date' => now()->addWeek()->toDateString(),
        ])->assertRedirect();

        $this->post(route('quote.resume.update', $token), [
            'first_name' => 'Helen',
            'last_name' => 'Home',
            'email' => 'helen.home.phase6@example.com',
        ])->assertRedirect();

        $home = Quotation::withoutGlobalScopes()->where('resume_token_hash', hash('sha256', $token))->firstOrFail();

        $this->assertSame('RIV', $home->brand->code);
        $this->assertNotNull($home->customer_id);
        $this->assertNull($home->latestVersion?->total);
        $this->assertFalse($home->latestVersion?->proposal_data['home_risk']['rated']);
        $this->assertFalse($home->latestVersion?->proposal_data['insurer_called']);
        $this->assertSame('House', $home->latestVersion?->proposal_data['home_risk']['values']['property_type']);
        $this->assertArrayNotHasKey('roof_construction', $home->latestVersion?->proposal_data['home_risk']['values'] ?? []);

        $this->get(route('quote.resume', $token))
            ->assertOk()
            ->assertSee('there is no premium to show')
            ->assertDontSee('£');

        $agent = $this->staff('sales-agent', $home->brand);
        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $home, 'section' => 'property']))
            ->assertOk()
            ->assertSee('House')
            ->assertSee('Roof construction');
    }

    public function test_broker_product_settings_do_not_authorise_external_rating(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('sales-manager', $riviera);
        $agent = $this->staff('sales-agent', $riviera);
        $product = Product::query()->where('code', 'home')->firstOrFail();

        $this->actingAs($agent)->post(route('product-control.channels.store', $product), [
            'public_quote' => '1',
            'internal_agent' => '1',
            'branch' => 'SHOULD-NOT-SAVE',
        ])->assertForbidden();

        $this->actingAs($manager)->post(route('product-control.channels.store', $product), [
            'public_quote' => '1',
            'internal_agent' => '0',
            'provider' => 'Open GI',
            'branch' => 'RIV-HOME',
            'scheme' => 'HOME',
            'rating_authorised' => '1',
            'aggregator' => '1',
        ])->assertRedirect();

        $settings = json_decode((string) DB::table('brand_product')
            ->where('brand_id', $riviera->id)
            ->where('product_id', $product->id)
            ->value('settings'), true);

        $this->assertTrue($settings['public_quote']);
        $this->assertFalse($settings['internal_agent']);
        $this->assertFalse($settings['rating_authorised']);
        $this->assertFalse($settings['aggregator']);
        $this->assertFalse($settings['purchase_online']);
        $this->assertSame('RIV-HOME', $settings['branch']);

        $this->actingAs($agent)->get(route('quotations.new'))
            ->assertOk()
            ->assertDontSee('Home — draft, rating not connected');
    }

    private function customer(Brand $brand, string $name, string $email, string $reference, string $postcode): Customer
    {
        $customer = Customer::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'type' => CustomerType::Individual,
            'reference' => $reference,
            'status' => CustomerStatus::Active,
            'first_name' => explode(' ', $name)[0],
            'last_name' => explode(' ', $name)[1],
            'display_name' => $name,
            'email' => $email,
        ]);

        CustomerAddress::query()->create([
            'customer_id' => $customer->id,
            'line_1' => '1 Test Street',
            'city' => 'Brighton',
            'postcode' => $postcode,
            'country' => 'GB',
            'is_primary' => true,
        ]);

        return $customer;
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
