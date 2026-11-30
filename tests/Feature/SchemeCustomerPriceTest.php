<?php

namespace Tests\Feature;

use App\Enums\ESignPackStatus;
use App\Enums\InsurerOutcome;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\BrokerSchemeControl;
use App\Models\Customer;
use App\Models\ESignPack;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\Product;
use App\Models\ProviderScheme;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Services\Pricing\SchemeCatalogue;
use App\Services\Quotes\PublicQuoteJourney;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchemeCustomerPriceTest extends TestCase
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

    public function test_an_authorised_fixed_discount_changes_the_customer_price_and_keeps_the_insurer_premium(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $option = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG', '1200.00', '144.00');
        $this->control($option, 'discount', 'amount', '100.00', 'commission', '100.00');

        $price = app(QuotedCustomerPrice::class)->explain($option);
        $again = app(QuotedCustomerPrice::class)->explain($option->fresh());

        $this->assertSame('1100.00', $price['customer_total']);
        $this->assertSame('1100.00', $again['customer_total']);
        $this->assertSame('1200.00', $price['original_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertSame('144.00', $option->fresh()->ipt);
        $this->assertSame('100.00', $price['commission_discount']);
        $this->assertSame('0.00', $price['broker_charge']);
        $this->assertSame('£100 discount included', $price['adjustment_label']);
        $this->assertNotSame('1344.00', $price['customer_total']);

        $agent = $this->staff('sales-agent', $brand);
        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $option->quoteVersion->quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('£1,100.00')
            ->assertSee('Insurer price £1,200.00')
            ->assertSee('£100 discount included')
            ->assertSee('Price breakdown')
            ->assertSee('Commission-funded discount');
    }

    public function test_percentage_and_increase_adjustments_round_half_up_without_changing_the_insurer_amount(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $discount = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG', '1200.00');
        $this->control($discount, 'discount', 'percent', '20.00', 'commission', '240.00');
        $increase = $this->quote($brand, 'EFCN', 'Eridge FC Taxi', '1200.00');
        $this->control($increase, 'increase', 'percent', '5.00', 'broker_fee', '60.00');
        $rounded = $this->quote($brand, 'SATN', 'SaT', '10.05');
        $this->control($rounded, 'discount', 'percent', '10.00', 'commission', '1.01');

        $prices = app(QuotedCustomerPrice::class);

        $this->assertSame('960.00', $prices->explain($discount)['customer_total']);
        $this->assertSame('20% discount included', $prices->explain($discount)['adjustment_label']);
        $this->assertSame('1260.00', $prices->explain($increase)['customer_total']);
        $this->assertSame('5% increase included', $prices->explain($increase)['adjustment_label']);
        $this->control($increase, 'increase', 'amount', '40.00', 'broker_fee', '40.00');
        $this->assertSame('40.00', $prices->explain($increase->fresh())['broker_charge']);
        $this->assertSame('1240.00', $prices->explain($increase->fresh())['customer_total']);
        $this->assertSame('1200.00', $increase->fresh()->total);
        $this->assertSame('9.04', $prices->explain($rounded)['customer_total']);
    }

    public function test_a_scheme_adjustment_does_not_cross_schemes_brands_or_providers(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $g2i = Brand::query()->where('code', 'G2I')->firstOrFail();
        $sport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $efca = $this->quote($riviera, 'EFCA', 'Eridge FC Taxi AGG', '1200.00');
        $efcn = $this->quote($riviera, 'EFCN', 'Eridge FC Taxi', '1200.00');
        $this->control($efca, 'discount', 'amount', '100.00', 'commission', '100.00');
        $g2iQuote = $this->quote($g2i, 'EFCA', 'Eridge FC Taxi AGG', '1200.00');
        $sportQuote = $this->quote($sport, 'EFCA', 'Eridge FC Taxi AGG', '1200.00', null, 'open_gi', 'private_car');
        $direct = $this->quote($riviera, 'EFCA', 'Eridge FC Taxi AGG', '1200.00', null, 'direct');

        $prices = app(QuotedCustomerPrice::class);

        $this->assertSame('1100.00', $prices->explain($efca)['customer_total']);
        $this->assertFalse($prices->explain($efcn)['adjustment_applied']);
        $this->assertSame('1200.00', $prices->explain($efcn)['customer_total']);
        $this->assertFalse($prices->explain($g2iQuote)['adjustment_applied']);
        $this->assertFalse($prices->explain($sportQuote)['adjustment_applied']);
        $this->assertFalse($prices->explain($direct)['adjustment_applied']);
        $this->assertSame('1200.00', $g2iQuote->fresh()->total);
    }

    public function test_unapproved_expired_unfunded_and_invalid_offers_do_not_change_the_price(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $prices = app(QuotedCustomerPrice::class);
        $option = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG', '1200.00');
        $control = $this->control($option, 'discount', 'amount', '100.00', 'commission', '100.00', ['adjustment_status' => 'draft', 'approved_at' => null]);
        $this->assertFalse($prices->explain($option)['adjustment_applied']);

        $control->update(['adjustment_status' => 'active', 'approved_at' => now(), 'effective_until' => now()->subDay()->toDateString()]);
        $this->assertFalse($prices->explain($option->fresh())['adjustment_applied']);

        $control->update(['effective_until' => null, 'permitted_limit' => '50.00']);
        $this->assertFalse($prices->explain($option->fresh())['adjustment_applied']);
        $this->assertStringContainsString('permitted limit', (string) $prices->explain($option->fresh())['adjustment_issue']);

        $control->update(['adjustment_value' => '5000.00', 'permitted_limit' => '5000.00']);
        $this->assertFalse($prices->explain($option->fresh())['adjustment_applied']);
        $this->assertSame('1200.00', $prices->explain($option->fresh())['customer_total']);

        $declined = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG', '1200.00', null, 'nvt', 'taxi', InsurerOutcome::Declined, $option->quoteVersion->quotation);
        $control->update(['adjustment_value' => '100.00', 'permitted_limit' => '100.00']);
        $this->assertFalse($prices->explain($declined)['adjustment_applied']);

        $referral = $this->quote($brand, 'EFCN', 'Eridge FC Taxi', '1200.00');
        $this->control($referral, 'discount', 'amount', '100.00', 'commission', '100.00', ['referral_only' => true]);
        $this->assertFalse($prices->explain($referral)['adjustment_applied']);
        $this->assertSame('1200.00', $option->fresh()->total);
    }

    public function test_selection_stores_the_customer_price_and_a_signed_quotation_stays_unchanged(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $cheap = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG', '1200.00');
        $dear = $this->quote($brand, 'EFCN', 'Eridge FC Taxi', '1200.00', null, 'nvt', 'taxi', InsurerOutcome::Quoted, $cheap->quoteVersion->quotation);
        $this->control($cheap, 'discount', 'amount', '100.00', 'commission', '100.00');
        $this->control($dear, 'increase', 'amount', '40.00', 'broker_fee', '40.00');
        $quotation = $cheap->quoteVersion->quotation;

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSeeInOrder(['£1,100.00', '£1,240.00']);

        $this->actingAs($agent)
            ->post(route('quotations.select-quote', $quotation), ['option' => $cheap->id])
            ->assertRedirect();

        $selection = InsurerQuoteSelection::query()->whereNull('superseded_at')->firstOrFail();
        $this->assertSame($cheap->id, $selection->insurer_quote_option_id);
        $this->assertSame('1100.00', $selection->annual_premium);
        $this->assertSame('1200.00', $selection->snapshot['total']);
        $this->assertSame('£100 discount included', $selection->snapshot['adjustment']['label']);
        $this->assertSame('1200.00', $cheap->fresh()->total);
        $this->assertSame('1100.00', Activity::query()->where('event', 'quote.insurer_selected')->firstOrFail()->properties['annual_premium']);

        $customer = app(QuotedCustomerPrice::class)->forStoredResult($quotation->fresh(), [
            'status' => 'quoted',
            'premium' => '1200.00',
            'insurer' => 'Eridge FC Taxi AGG',
            'scheme' => 'Eridge FC Taxi AGG',
            'scheme_id' => 'EFCA',
        ]);
        $this->assertSame('1100.00', $customer['customer_total']);
        $this->assertSame(app(QuotedCustomerPrice::class)->explain($cheap)['customer_total'], $customer['customer_total']);

        $quotation->current_step = 'summary';
        $quotation->save();
        $proposal = $quotation->latestVersion->proposal_data ?? [];
        $proposal['insurer_results'] = [[
            'status' => 'quoted',
            'premium' => '1200.00',
            'insurer' => 'Eridge FC Taxi AGG',
            'scheme' => 'Eridge FC Taxi AGG',
            'scheme_id' => 'EFCA',
        ]];
        $quotation->latestVersion->proposal_data = $proposal;
        $quotation->latestVersion->save();
        app(PublicQuoteJourney::class)->selectResult($quotation->fresh(), 0);
        $this->assertSame('1100.00', $quotation->fresh()->latestVersion->proposal_data['selection']['premium']);
        $this->assertSame('1200.00', $quotation->fresh()->latestVersion->proposal_data['selection']['insurer_premium']);

        ESignPack::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'version_number' => 1,
            'reference' => 'ESN-PRICE-1',
            'status' => ESignPackStatus::Signed,
            'risk_hash' => hash('sha256', 'signed-price'),
            'snapshot' => ['facts' => ['customer_premium' => '1100.00']],
            'document_ids' => [],
            'created_by' => $agent->id,
        ]);
        $control = BrokerSchemeControl::query()->where('provider_scheme_id', ProviderScheme::query()->where('scheme_code', 'EFCA')->where('brand_id', $brand->id)->firstOrFail()->id)->firstOrFail();
        $control->update(['adjustment_value' => '150.00', 'permitted_limit' => '150.00']);

        $this->actingAs($agent)
            ->post(route('quotations.recalculate-price', $quotation))
            ->assertSessionHasErrors('option');
        $this->assertSame('1100.00', $selection->fresh()->annual_premium);
        $this->assertSame('1200.00', $cheap->fresh()->total);
        $this->assertSame('1100.00', ESignPack::query()->firstOrFail()->snapshot['facts']['customer_premium']);
    }

    public function test_a_manager_can_authorise_a_scheme_and_preview_it_before_it_is_live(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('product-manager', $brand, 'Pricing Manager');
        $option = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG', '1200.00');
        app(SchemeCatalogue::class)->sync($brand, $manager);
        $scheme = ProviderScheme::query()->where('brand_id', $brand->id)->where('scheme_code', 'EFCA')->firstOrFail();

        $this->actingAs($manager)
            ->put(route('pricing.schemes.update', $scheme), $this->form('discount', '100', 'draft'))
            ->assertRedirect();
        $this->assertSame('draft', $scheme->control->fresh()->adjustment_status);
        $this->assertFalse(app(QuotedCustomerPrice::class)->explain($option->fresh())['adjustment_applied']);

        $this->actingAs($manager)
            ->put(route('pricing.schemes.update', $scheme), $this->form('discount', '100', 'active', ''))
            ->assertSessionHasErrors('funding_source');

        $this->actingAs($manager)
            ->put(route('pricing.schemes.update', $scheme), $this->form('discount', '100', 'active'))
            ->assertRedirect();

        $this->actingAs($manager)
            ->get(route('pricing.index'))
            ->assertOk()
            ->assertSee('Active')
            ->assertDontSee('Preview, not a quotation');
        $this->actingAs($manager)
            ->get(route('pricing.schemes.form', $scheme))
            ->assertOk()
            ->assertSee('Preview, not a quotation')
            ->assertSee('Final customer price £1,100.00');

        $this->assertSame('1100.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertTrue($scheme->audits()->where('action', 'updated')->exists());
    }

    private function quote(
        Brand $brand,
        string $scheme,
        string $name,
        string $total,
        ?string $ipt = null,
        string $provider = 'nvt',
        string $product = 'taxi',
        InsurerOutcome $outcome = InsurerOutcome::Quoted,
        ?Quotation $quotation = null,
    ): InsurerQuoteOption {
        if (! $quotation instanceof Quotation) {
            $suffix = strtoupper(substr(sha1($brand->code.$scheme.uniqid('', true)), 0, 8));
            $customer = Customer::query()->create([
                'brand_id' => $brand->id,
                'legal_entity_id' => $brand->legal_entity_id,
                'type' => 'individual',
                'reference' => 'CUS-PRC-'.$suffix,
                'status' => 'active',
                'display_name' => 'Price Customer',
            ]);
            $quotation = Quotation::query()->create([
                'brand_id' => $brand->id,
                'legal_entity_id' => $brand->legal_entity_id,
                'customer_id' => $customer->id,
                'product_id' => Product::query()->where('code', $product)->firstOrFail()->id,
                'reference' => 'QTE-PRC-'.$suffix,
                'status' => 'draft',
                'source' => 'agent',
                'inception_date' => '2026-12-01',
                'currency' => 'GBP',
            ]);
            $quotation->versions()->create([
                'version_number' => 1,
                'status' => 'draft',
                'proposal_data' => [],
            ]);
        }

        return $quotation->fresh()->latestVersion->options()->create([
            'status' => $outcome === InsurerOutcome::Quoted ? 'quoted' : 'declined',
            'outcome' => $outcome,
            'provider' => $provider,
            'result_source' => 'uat',
            'gross_premium' => $total,
            'ipt' => $ipt,
            'total' => $total,
            'currency' => 'GBP',
            'response_data' => [
                'insurer_name' => $name,
                'scheme' => $name,
                'scheme_id' => $scheme,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function control(
        InsurerQuoteOption $option,
        string $direction,
        string $basis,
        string $value,
        string $funding,
        string $limit,
        array $overrides = [],
    ): BrokerSchemeControl {
        $option->loadMissing('quoteVersion.quotation.product');
        $quotation = $option->quoteVersion->quotation;
        $response = $option->response_data;
        $scheme = ProviderScheme::query()->firstOrCreate(
            [
                'brand_id' => $quotation->brand_id,
                'provider_key' => app(SchemeCatalogue::class)->keyForQuote($option),
            ],
            [
                'provider' => $option->provider,
                'product_code' => $quotation->product->code,
                'insurer_name' => $response['insurer_name'],
                'scheme_code' => $response['scheme_id'],
                'scheme_name' => $response['scheme'],
                'discovery_status' => 'discovered',
                'source_label' => 'Stored quotation response',
            ],
        );
        $attributes = [
            'brand_id' => $quotation->brand_id,
            'active' => true,
            'new_business' => true,
            'renewals' => true,
            'agent_available' => true,
            'customer_available' => true,
            'referral_only' => false,
            'adjustment_direction' => $direction,
            'adjustment_basis' => $basis,
            'adjustment_value' => $value,
            'adjustment_status' => 'active',
            'funding_source' => $funding,
            'permitted_limit' => $limit,
            'approved_at' => now(),
            ...$overrides,
        ];
        $existing = $scheme->control;

        if ($existing instanceof BrokerSchemeControl) {
            $existing->fill($attributes)->save();

            return $existing->fresh();
        }

        return $scheme->control()->create($attributes);
    }

    /**
     * @return array<string, string>
     */
    private function form(string $direction, string $value, string $status, string $funding = 'commission'): array
    {
        return [
            'active' => '1',
            'new_business' => '1',
            'renewals' => '1',
            'agent_available' => '1',
            'customer_available' => '1',
            'referral_only' => '0',
            'discovery_status' => 'discovered',
            'adjustment_direction' => $direction,
            'adjustment_basis' => 'amount',
            'adjustment_value' => $value,
            'adjustment_status' => $status,
            'funding_source' => $funding,
            'permitted_limit' => $status === 'active' && $funding !== '' ? $value : '',
            'notes' => 'Authorised brokerage adjustment',
        ];
    }

    private function staff(string $role, Brand $brand, string $name = 'Price Agent'): User
    {
        $user = User::factory()->create([
            'name' => $name,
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
