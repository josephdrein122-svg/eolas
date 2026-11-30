<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Enums\RuleAuthority;
use App\Enums\RuleKind;
use App\Enums\RuleStatus;
use App\Integrations\Nvt\NvtAnswerTranslator;
use App\Models\Brand;
use App\Models\CommercialRule;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Commercial\BrandProductChannels;
use App\Services\Quotes\PublicQuoteJourney;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class QuoteRatingConfigurationTest extends TestCase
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

    public function test_broker_settings_choose_the_provider_and_do_not_authorise_a_request(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('sales-manager', $riviera);
        $taxi = Product::query()->where('code', 'taxi')->firstOrFail();

        $this->actingAs($manager)->post(route('product-control.channels.store', $taxi), [
            'public_quote' => '1',
            'internal_agent' => '1',
            'rating_enabled' => '1',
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
            'rating_authorised' => '1',
            'aggregator' => '1',
            'instructions' => 'Use the confirmed Taxi product.',
        ])->assertRedirect();

        $settings = json_decode((string) DB::table('brand_product')
            ->where('brand_id', $riviera->id)
            ->where('product_id', $taxi->id)
            ->value('settings'), true);

        $this->assertSame('NVT', $settings['provider']);
        $this->assertSame('TX', $settings['product_code']);
        $this->assertSame('riviera-test', $settings['intermediary']);
        $this->assertSame('nvt-uat', $settings['credentials_reference']);
        $this->assertTrue($settings['rating_enabled']);
        $this->assertFalse($settings['rating_authorised']);
        $this->assertFalse($settings['aggregator']);
        $this->assertFalse($settings['purchase_online']);

        $this->actingAs($manager)->get(route('product-control.show', $taxi))
            ->assertOk()
            ->assertSee('Product code')
            ->assertSee('Taxi’s confirmed NVT product is TX')
            ->assertSee('Submission authorisation')
            ->assertSee('No published commercial rule is stored for this broker and product');

        $home = Product::query()->where('code', 'home')->firstOrFail();

        $this->actingAs($manager)->get(route('product-control.show', $home))
            ->assertOk()
            ->assertSee('Open GI Home mapping')
            ->assertSee('Property type')
            ->assertSee('No field inside requestXML or riskXML is confirmed for this question.')
            ->assertSee('Shown when claims is yes.')
            ->assertDontSee('<PropertyType');

        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $privateCar = Product::query()->where('code', 'private_car')->firstOrFail();

        $this->actingAs($this->staff('sales-manager', $allSport))->get(route('product-control.show', $privateCar))
            ->assertOk()
            ->assertSee('Private Car rating gaps')
            ->assertSee('Taxi product TX is not used.')
            ->assertSee('Open GI rating stays closed until an authorised administrator requests it.')
            ->assertSee('No RequestorID is configured for this broker.');
    }

    public function test_a_description_is_translated_from_the_confirmed_list_and_a_second_click_cannot_start_another_request(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $riviera);
        $quotation = $this->taxiQuote($agent);
        $this->storeAnswers($quotation, 'not listed');
        $this->authorise($riviera);
        config(['integrations.providers.nvt.endpoints.uat.enumeration' => 'https://nvt.test/Enumeration']);
        Http::fake(fn (Request $request) => $this->nvtResponse($request));

        $this->actingAs($agent)->post(route('quotations.agent.rate', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', 'The quotation is missing answers required before NVT can be asked. No request was sent.');

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'NewBusinessQuote'));

        $recorded = count(Http::recorded());

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertDontSee('Vehicle use is not in the confirmed NVT list');

        $this->assertCount($recorded, Http::recorded());

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('Vehicle use is not in the confirmed NVT list')
            ->assertDontSee('Get Insurer Quotes')
            ->assertDontSee('uat-secret');

        $translated = app(NvtAnswerTranslator::class)->translate(
            ['usage' => 'Public hire'],
            ['Usage' => ['PH' => 'Public hire']],
        );
        $this->assertSame('PH', $translated['answers']['usage']);

        $this->storeAnswers($quotation, 'Public hire');

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('Where the vehicle is kept during the day has no confirmed NVT code')
            ->assertSee('Registered owner has no confirmed NVT code')
            ->assertSee('not in the confirmed NewBusinessQuote request')
            ->assertDontSee('Get Insurer Quotes')
            ->assertDontSee('uat-secret');

        $this->actingAs($agent)->post(route('quotations.agent.rate', $quotation))->assertRedirect();

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'NewBusinessQuote'));
    }

    public function test_a_published_broker_fee_stays_separate_from_the_insurer_premium(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $riviera);
        $quotation = $this->taxiQuote($agent);
        $product = Product::query()->where('code', 'taxi')->firstOrFail();

        CommercialRule::query()->create([
            'brand_id' => $riviera->id,
            'family_id' => (string) Str::ulid(),
            'version' => 1,
            'product_id' => $product->id,
            'kind' => RuleKind::BrokerFee,
            'name' => 'Taxi broker fee',
            'authority' => RuleAuthority::Riviera,
            'calculation_basis' => 'fixed',
            'value' => '25.00',
            'application_method' => 'add',
            'applies_to_quote' => true,
            'status' => RuleStatus::Published,
            'effective_from' => now()->subDay()->toDateString(),
        ]);

        $quotation->latestVersion->options()->create([
            'status' => QuoteStatus::Quoted,
            'outcome' => InsurerOutcome::Quoted,
            'provider' => 'nvt',
            'result_source' => 'uat',
            'gross_premium' => '100.00',
            'ipt' => '12.00',
            'fees' => '0.00',
            'total' => '100.00',
            'currency' => 'GBP',
            'response_data' => ['customer_visible' => false, 'insurer_name' => 'Harbour'],
        ]);

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('£100.00')
            ->assertSee('£12.00')
            ->assertSee('£25.00')
            ->assertSee('£125.00')
            ->assertSee('IPT is the amount returned by the insurer and is not added again.')
            ->assertDontSee('£137.00');
    }

    public function test_public_taxi_keeps_the_quotation_when_rating_is_not_configured(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $riviera);
        $quotation = $this->taxiQuote($agent);
        $quotation->forceFill([
            'source' => 'quote_buy',
            'current_step' => 'summary',
        ])->save();

        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.quote_authorised' => true,
            'integrations.providers.nvt.endpoints.uat.quote' => 'https://nvt.test/NewBusinessQuote',
        ]);
        Http::fake();

        app(PublicQuoteJourney::class)->ensureRated($quotation->fresh());

        Http::assertNothingSent();
        $notice = (string) ($quotation->fresh()->latestVersion->proposal_data['rating_notice'] ?? '');
        $this->assertStringContainsString('Provider mapping incomplete', $notice);
        $this->assertStringContainsString('no price has been calculated', $notice);
    }

    private function nvtResponse(Request $request): mixed
    {
        if (($request->data()['Type'] ?? null) === 'Usage') {
            return Http::response([
                'Content' => ['Enumerations' => [
                    ['DE_SHOW' => 'Y', 'DE_CODE' => 'PH', 'DE_DESC' => 'Public hire', 'DE_SEQ' => 1],
                ]],
            ]);
        }

        if (str_contains($request->url(), 'NewBusinessQuote')) {
            return Http::response(['Content' => ['Quotes' => []]]);
        }

        return Http::response(['Content' => ['Enumerations' => []]]);
    }

    private function authorise(Brand $brand): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.quote_authorised' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.intermediary' => 'riviera-test',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.endpoints.uat.quote' => 'https://nvt.test/NewBusinessQuote',
        ]);

        app(BrandProductChannels::class)->store($brand, Product::query()->where('code', 'taxi')->firstOrFail(), [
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
            'instructions' => 'Confirmed Taxi product TX.',
        ]);
    }

    private function taxiQuote(User $agent): Quotation
    {
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'taxi')->firstOrFail()->id,
            'first_name' => 'Robin',
            'last_name' => 'Caller',
            'email' => 'robin.rating@example.com',
            'phone' => '01273000111',
            'confirm_not_duplicate' => '1',
        ])->assertRedirect();

        return Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'robin.rating@example.com'))->firstOrFail();
    }

    private function storeAnswers(Quotation $quotation, string $usage): void
    {
        $version = $quotation->latestVersion;
        $proposal = $version->proposal_data ?? [];
        $proposal['answers'] = [
            'vehicle' => [
                'registration' => 'TX12 ABC',
                'make' => 'Ford',
                'model' => 'Galaxy',
                'year' => '2021',
                'engine_size' => '1997',
                'fuel' => 'Diesel',
                'transmission' => 'Manual',
                'estimated_value' => '12000',
                'seats' => '6',
                'imported' => 'no',
                'right_hand_drive' => 'yes',
                'abi_code' => '12345678',
            ],
            'cover' => [
                'cover_required' => 'comprehensive',
                'voluntary_excess' => '250',
                'kept_day' => 'depot',
                'owner' => 'company',
                'usage' => $usage,
                'ncb_years' => '3',
                'ncb_protected' => 'no',
                'ncb_earned_on' => 'PC',
                'keeper' => 'proposer',
                'licensing_authority' => 'Brighton',
                'annual_mileage' => '30000',
                'kept_overnight' => 'drive',
                'inception_date' => now()->addWeek()->toDateString(),
            ],
            'about' => [
                'title' => 'Ms',
                'first_name' => 'Robin',
                'last_name' => 'Caller',
                'gender' => 'Female',
                'phone' => '01273000111',
                'email' => 'robin.rating@example.com',
                'date_of_birth' => '1984-04-12',
                'resident_date' => '1990-01-01',
                'occupation_code' => 'TX1',
                'employment_code' => '999',
                'legal_type' => '008',
                'postcode' => 'BN1 4GH',
                'address_line_1' => '18 Kingsway',
                'city' => 'Brighton',
                'marital_status' => 'single',
                'occupation' => 'TD',
            ],
            'licence' => [
                'licence_date' => '2010-01-01',
                'licence_type' => 'F',
                'licence_number' => 'PATEL123456AB1CD',
                'qualifications' => 'no',
            ],
        ];
        $version->proposal_data = $proposal;
        $version->save();
    }

    public function test_product_control_is_the_single_setup_list_for_a_manager(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('product-manager', $riviera);
        $agent = $this->staff('sales-agent', $riviera);

        $this->actingAs($manager)->get(route('products.index'))
            ->assertRedirect(route('product-control.index'));

        $this->actingAs($manager)->get(route('product-control.index'))
            ->assertOk()
            ->assertSee('Product Control Centre')
            ->assertSee('Configure product')
            ->assertSeeInOrder(['Taxi', 'Courier', 'Private Car'])
            ->assertSee('private_car')
            ->assertDontSee('Home')
            ->assertDontSee('GAP')
            ->assertDontSee('Wedding')
            ->assertDontSee('Commercial')
            ->assertDontSee(route('products.index'));

        $this->actingAs($agent)->get(route('products.index'))
            ->assertOk()
            ->assertSee('Products');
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
