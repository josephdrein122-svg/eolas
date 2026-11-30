<?php

namespace Tests\Feature;

use App\Enums\ESignPackStatus;
use App\Enums\InsurerOutcome;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\ESignPack;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\PricingRule;
use App\Models\PricingRuleAudit;
use App\Models\Product;
use App\Models\ProviderScheme;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Services\Pricing\PricingRuleAuthorisation;
use App\Services\Pricing\PricingRuleEvaluator;
use App\Services\Pricing\SchemeCatalogue;
use App\Services\Quotes\PublicQuoteJourney;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PricingRuleTest extends TestCase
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

    public function test_a_postcode_district_rule_discounts_only_the_matching_district(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $matched = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG');
        $other = $this->quote($brand, 'EFCN', 'Eridge FC Taxi', answers: ['postcode' => 'TQ1 1AA']);
        $this->rule($brand, $this->scheme($matched), [
            'provider_scheme_id' => null,
            'name' => 'TQ4 discount',
            'rule_type' => 'postcode_discount',
            'condition_field' => 'postcode_district',
            'condition_operator' => 'eq',
            'condition_value' => 'tq4',
            'action' => 'discount',
            'calculation_basis' => 'amount',
            'adjustment_value' => '25.00',
            'funding_source' => 'commission',
            'permitted_limit' => '25.00',
        ]);

        $prices = app(QuotedCustomerPrice::class);
        $match = $prices->explain($matched->fresh());

        $this->assertSame('1175.00', $match['customer_total']);
        $this->assertSame('1200.00', $match['original_total']);
        $this->assertSame('1200.00', $matched->fresh()->total);
        $this->assertSame('£25 discount included', $match['adjustment_label']);
        $this->assertSame('1200.00', $prices->explain($other->fresh())['customer_total']);
    }

    public function test_a_premium_band_can_discount_from_commission_or_the_broker_fee(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $option = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG');
        $band = [
            'provider_scheme_id' => null,
            'name' => '1000 to 2001',
            'rule_type' => 'premium_band',
            'condition_field' => 'annual_premium',
            'condition_operator' => 'between',
            'condition_value' => '1000',
            'condition_value_to' => '2001',
            'action' => 'discount',
            'calculation_basis' => 'percent',
            'adjustment_value' => '10',
            'permitted_limit' => '250.00',
        ];
        $commission = $this->rule($brand, $this->scheme($option), [...$band, 'funding_source' => 'commission']);
        $evaluator = app(PricingRuleEvaluator::class);
        $inside = $evaluator->measure($commission, $option, '1500.00');
        $outside = $evaluator->measure($commission, $option, '2500.00');

        $this->assertTrue($inside['matched']);
        $this->assertSame('1350.00', $inside['final_if_authorised']);
        $this->assertFalse($outside['matched']);
        $this->assertSame('2500.00', $outside['final_if_authorised']);
        $this->assertSame([], PricingRuleAuthorisation::errors([
            ...$band,
            'status' => 'active',
            'funding_source' => 'broker_fee',
            'rationale' => 'Band agreed with the brokerage.',
        ]));

        $broker = $this->rule($brand, $this->scheme($option), [...$band, 'name' => 'Broker band', 'priority' => 20, 'funding_source' => 'broker_fee']);
        $brokerPrice = $evaluator->measure($broker, $option, '1500.00');

        $this->assertSame('1350.00', $brokerPrice['final_if_authorised']);

        $refused = $this->rule($brand, $this->scheme($option), [
            'provider_scheme_id' => null,
            'name' => 'Postcode from the broker fee',
            'funding_source' => 'broker_fee',
            'priority' => 30,
        ]);
        $postcode = $evaluator->measure($refused, $option, '1500.00');

        $this->assertTrue($postcode['matched']);
        $this->assertSame('1500.00', $postcode['final_if_authorised']);
    }

    public function test_an_age_band_adds_an_authorised_broker_charge(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $young = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG');
        $older = $this->quote($brand, 'EFCN', 'Eridge FC Taxi', answers: ['date_of_birth' => '1990-01-01']);
        $this->rule($brand, $this->scheme($young), [
            'provider_scheme_id' => null,
            'name' => 'Age 21 to 24',
            'rule_type' => 'age_band',
            'condition_field' => 'driver_age',
            'condition_operator' => 'between',
            'condition_value' => '21',
            'condition_value_to' => '24',
            'action' => 'increase',
            'calculation_basis' => 'amount',
            'adjustment_value' => '40.00',
            'funding_source' => 'broker_fee',
            'permitted_limit' => '40.00',
        ]);

        $prices = app(QuotedCustomerPrice::class);

        $this->assertSame('1240.00', $prices->explain($young->fresh())['customer_total']);
        $this->assertSame('£40 broker charge included', $prices->explain($young->fresh())['adjustment_label']);
        $this->assertSame('1200.00', $young->fresh()->total);
        $this->assertSame('1200.00', $prices->explain($older->fresh())['customer_total']);
    }

    public function test_adjustment_desks_match_combined_conditions_and_stay_on_separate_pages(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $london = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG', answers: [
            'postcode' => 'N1 2AB',
            'claims' => 'yes',
            'licence_date' => '2010-01-01',
        ]);
        $devon = $this->quote($brand, 'EFCN', 'Eridge FC Taxi', answers: [
            'postcode' => 'TQ4 6HA',
            'claims' => 'no',
            'licence_date' => '2024-01-01',
        ]);
        $blank = $this->quote($brand, 'MHRN', 'Markerstudy', answers: ['postcode' => 'TQ4 6HA']);
        $evaluator = app(PricingRuleEvaluator::class);
        $this->rule($brand, $this->scheme($london), [
            'provider_scheme_id' => null,
            'name' => 'Mid premium',
            'rule_type' => 'adjustment',
            'condition_field' => 'annual_premium',
            'condition_operator' => 'between',
            'condition_value' => '1000',
            'condition_value_to' => '2000',
            'calculation_basis' => 'percent',
            'adjustment_value' => '10',
            'permitted_limit' => '400.00',
        ]);
        $combined = $this->rule($brand, $this->scheme($london), [
            'provider_scheme_id' => null,
            'name' => 'High premium in N1',
            'rule_type' => 'adjustment',
            'priority' => 20,
            'condition_field' => 'annual_premium',
            'condition_operator' => 'between',
            'condition_value' => '4001',
            'condition_value_to' => '6000',
            'extra_conditions' => [[
                'field' => 'postcode',
                'operator' => 'starts_with',
                'value' => 'N1',
            ]],
            'calculation_basis' => 'percent',
            'adjustment_value' => '10',
            'permitted_limit' => '600.00',
        ]);
        $place = $this->rule($brand, $this->scheme($devon), [
            'provider_scheme_id' => null,
            'name' => 'Devon half',
            'rule_type' => 'adjustment',
            'priority' => 30,
            'condition_field' => 'location',
            'condition_operator' => 'eq',
            'condition_value' => 'Devon',
            'calculation_basis' => 'percent',
            'adjustment_value' => '50',
            'permitted_limit' => '3000.00',
        ]);
        $claims = $this->rule($brand, $this->scheme($london), [
            'provider_scheme_id' => null,
            'name' => 'Claims loading',
            'rule_type' => 'adjustment',
            'priority' => 40,
            'condition_field' => 'claims',
            'condition_operator' => 'eq',
            'condition_value' => 'yes',
            'action' => 'increase',
            'funding_source' => 'broker_fee',
            'calculation_basis' => 'amount',
            'adjustment_value' => '80.00',
            'permitted_limit' => '80.00',
        ]);
        $experience = $this->rule($brand, $this->scheme($devon), [
            'provider_scheme_id' => null,
            'name' => 'New drivers',
            'rule_type' => 'adjustment',
            'priority' => 50,
            'condition_field' => 'licence_years',
            'condition_operator' => 'lte',
            'condition_value' => '2',
            'action' => 'increase',
            'funding_source' => 'broker_fee',
            'calculation_basis' => 'amount',
            'adjustment_value' => '30.00',
            'permitted_limit' => '30.00',
        ]);

        $mid = PricingRule::query()->where('name', 'Mid premium')->firstOrFail();
        $this->assertSame('1350.00', $evaluator->measure($mid, $london, '1500.00')['final_if_authorised']);
        $this->assertFalse($evaluator->measure($mid, $london, '2500.00')['matched']);
        $this->assertTrue($evaluator->measure($combined, $london, '5000.00')['matched']);
        $this->assertFalse($evaluator->measure($combined, $devon, '5000.00')['matched']);
        $this->assertFalse($evaluator->measure($combined, $london, '3000.00')['matched']);
        $this->assertTrue($evaluator->measure($place, $devon, '5000.00')['matched']);
        $this->assertFalse($evaluator->measure($place, $london, '5000.00')['matched']);
        $this->assertTrue($evaluator->measure($claims, $london, '1500.00')['matched']);
        $this->assertFalse($evaluator->measure($claims, $devon, '1500.00')['matched']);
        $this->assertFalse($evaluator->measure($claims, $blank, '1500.00')['matched']);
        $this->assertTrue($evaluator->measure($experience, $devon, '1500.00')['matched']);
        $this->assertFalse($evaluator->measure($experience, $london, '1500.00')['matched']);

        $manager = $this->staff('product-manager', $brand);
        $this->actingAs($manager)
            ->get(route('pricing.index', ['section' => 'premium']))
            ->assertOk()
            ->assertSee('Add a premium adjustment')
            ->assertSee('Mid premium')
            ->assertSee('High premium in N1');
        $this->actingAs($manager)
            ->get(route('pricing.index', ['section' => 'location']))
            ->assertOk()
            ->assertSee('Add a location adjustment')
            ->assertSee('Devon half');
        $this->actingAs($manager)
            ->get(route('pricing.index', ['section' => 'history']))
            ->assertOk()
            ->assertSee('Claims loading');
        $this->actingAs($manager)
            ->get(route('pricing.index', ['section' => 'driver']))
            ->assertOk()
            ->assertSee('New drivers');
    }

    public function test_a_licensing_authority_rule_requires_referral_without_rewriting_the_offer(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $torbay = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG');
        $other = $this->quote($brand, 'EFCN', 'Eridge FC Taxi', answers: ['licensing_authority' => 'Brighton']);
        $this->rule($brand, $this->scheme($torbay), [
            'provider_scheme_id' => null,
            'name' => 'Torbay referral',
            'rule_type' => 'licensing_referral',
            'condition_field' => 'licensing_authority',
            'condition_operator' => 'eq',
            'condition_value' => 'Torbay',
            'action' => 'refer',
            'calculation_basis' => null,
            'adjustment_value' => null,
            'funding_source' => null,
            'permitted_limit' => null,
            'rationale' => 'Torbay needs a manager review before this offer is used.',
        ]);

        $prices = app(QuotedCustomerPrice::class);
        $shown = $prices->explain($torbay->fresh());

        $this->assertTrue($shown['referral']);
        $this->assertFalse($shown['excluded']);
        $this->assertSame('1200.00', $shown['customer_total']);
        $this->assertSame('1200.00', $torbay->fresh()->total);
        $this->assertSame(InsurerOutcome::Quoted, $torbay->fresh()->outcome);
        $this->assertFalse($prices->explain($other->fresh())['referral']);

        $this->actingAs($agent)
            ->post(route('quotations.select-quote', $torbay->quoteVersion->quotation), ['option' => $torbay->id])
            ->assertSessionHasErrors('option');
        $this->assertSame(InsurerOutcome::Quoted, $torbay->fresh()->outcome);
        $this->assertNull(InsurerQuoteSelection::query()->first());

        $quotation = $torbay->quoteVersion->quotation;
        $quotation->source = 'quote_buy';
        $quotation->current_step = 'summary';
        $quotation->save();
        $this->storeResults($quotation, $torbay);

        try {
            app(PublicQuoteJourney::class)->selectResult($quotation->fresh(), 0);
            $this->fail('A referred offer was selected.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $this->assertArrayNotHasKey('selection', $quotation->fresh()->latestVersion->proposal_data);
    }

    public function test_a_scheme_exclusion_hides_one_scheme_and_is_not_an_insurer_decline(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $old = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG');
        $kept = $this->quote($brand, 'EFCN', 'Eridge FC Taxi', $old->quoteVersion->quotation);
        $youngVehicle = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG', answers: ['year' => '2024']);
        $scheme = $this->scheme($old);
        $this->rule($brand, $scheme, [
            'name' => 'Older vehicle exclusion',
            'rule_type' => 'scheme_exclusion',
            'condition_field' => 'vehicle_age',
            'condition_operator' => 'gt',
            'condition_value' => '10',
            'action' => 'exclude',
            'calculation_basis' => null,
            'adjustment_value' => null,
            'funding_source' => null,
            'permitted_limit' => null,
            'rationale' => 'This scheme is hidden when the vehicle is older than the threshold.',
        ]);

        $prices = app(QuotedCustomerPrice::class);
        $hidden = $prices->explain($old->fresh());

        $this->assertTrue($hidden['excluded']);
        $this->assertFalse($hidden['referral']);
        $this->assertSame('1200.00', $hidden['original_total']);
        $this->assertSame('1200.00', $old->fresh()->total);
        $this->assertSame(InsurerOutcome::Quoted, $old->fresh()->outcome);
        $this->assertFalse($prices->explain($kept->fresh())['excluded']);
        $this->assertFalse($prices->explain($youngVehicle->fresh())['excluded']);

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $old->quoteVersion->quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('Not offered by this brokerage')
            ->assertSee('This is not an insurer decline.');

        $quotation = $old->quoteVersion->quotation;
        $quotation->source = 'quote_buy';
        $quotation->current_step = 'summary';
        $quotation->save();
        $this->storeResults($quotation, $old);
        $html = view('quote.partials.results', [
            'product' => 'taxi',
            'quotation' => $quotation->fresh(['latestVersion.options']),
            'token' => 'stored-token',
        ])->render();

        $this->assertStringContainsString('No insurer offered a price.', $html);
        $this->assertStringNotContainsString('Select quote', $html);
        $this->assertStringNotContainsString('Declined', $html);

        try {
            app(PublicQuoteJourney::class)->selectResult($quotation->fresh(), 0);
            $this->fail('An excluded scheme was selected.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $this->assertSame(InsurerOutcome::Quoted, $old->fresh()->outcome);
    }

    public function test_fixed_and_percentage_rules_apply_together_and_a_tie_applies_neither(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $option = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG');
        $scheme = $this->scheme($option);
        $this->rule($brand, $scheme, [
            'name' => 'Fixed discount',
            'priority' => 10,
            'adjustment_value' => '25.00',
            'permitted_limit' => '25.00',
        ]);
        $this->rule($brand, $scheme, [
            'name' => 'Percentage charge',
            'rule_type' => 'age_band',
            'priority' => 20,
            'condition_field' => 'driver_age',
            'condition_operator' => 'between',
            'condition_value' => '21',
            'condition_value_to' => '24',
            'action' => 'increase',
            'calculation_basis' => 'percent',
            'adjustment_value' => '10.00',
            'funding_source' => 'broker_fee',
            'permitted_limit' => '120.00',
        ]);

        $price = app(QuotedCustomerPrice::class)->explain($option->fresh());

        $this->assertSame('1295.00', $price['customer_total']);
        $this->assertSame('25.00', $price['commission_discount']);
        $this->assertSame('120.00', $price['broker_charge']);
        $this->assertSame('1200.00', $price['original_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertStringContainsString('£25 discount included', (string) $price['adjustment_label']);
        $this->assertStringContainsString('10% broker charge included', (string) $price['adjustment_label']);

        $this->rule($brand, $scheme, [
            'name' => 'Tied discount',
            'priority' => 10,
            'adjustment_value' => '40.00',
            'permitted_limit' => '40.00',
        ]);
        $tied = app(QuotedCustomerPrice::class)->explain($option->fresh());

        $this->assertSame('1320.00', $tied['customer_total']);
        $this->assertSame('0.00', $tied['commission_discount']);
        $this->assertStringContainsString('Overlapping pricing rules', (string) $tied['adjustment_issue']);
    }

    public function test_a_lower_priority_number_wins_when_two_discounts_match(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $option = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG');
        $scheme = $this->scheme($option);
        $this->rule($brand, $scheme, ['name' => 'Later discount', 'priority' => 30, 'adjustment_value' => '40.00', 'permitted_limit' => '40.00']);
        $this->rule($brand, $scheme, ['name' => 'First discount', 'priority' => 5, 'adjustment_value' => '25.00', 'permitted_limit' => '25.00']);

        $price = app(QuotedCustomerPrice::class)->explain($option->fresh());

        $this->assertSame('1175.00', $price['customer_total']);
        $this->assertSame(['First discount'], $price['rule_matches']);
    }

    public function test_riviera_rules_do_not_change_another_brands_quotation(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $g2i = Brand::query()->where('code', 'G2I')->firstOrFail();
        $rivieraQuote = $this->quote($riviera, 'EFCA', 'Eridge FC Taxi AGG');
        $g2iQuote = $this->quote($g2i, 'EFCA', 'Eridge FC Taxi AGG');
        $this->rule($riviera, $this->scheme($rivieraQuote), ['provider_scheme_id' => null]);

        $prices = app(QuotedCustomerPrice::class);

        $this->assertSame('1175.00', $prices->explain($rivieraQuote->fresh())['customer_total']);
        $this->assertSame('1200.00', $prices->explain($g2iQuote->fresh())['customer_total']);
        $this->assertSame('1200.00', $g2iQuote->fresh()->total);
    }

    public function test_agent_and_customer_prices_match_for_the_same_authorised_rule(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $option = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG');
        $this->rule($brand, $this->scheme($option));
        $quotation = $option->quoteVersion->quotation;
        $prices = app(QuotedCustomerPrice::class);

        $quotation->source = 'agent';
        $quotation->save();
        $agent = $prices->explain($option->fresh());

        $quotation->source = 'quote_buy';
        $quotation->save();
        $customer = $prices->forStoredResult($quotation->fresh(), [
            'status' => 'quoted',
            'premium' => '1200.00',
            'insurer' => 'Eridge FC Taxi AGG',
            'scheme' => 'Eridge FC Taxi AGG',
            'scheme_id' => 'EFCA',
        ]);

        $this->assertSame('1175.00', $agent['customer_total']);
        $this->assertSame($agent['customer_total'], $customer['customer_total']);
        $this->assertSame('1200.00', $customer['original_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
    }

    public function test_a_signed_quotation_keeps_the_accepted_price_after_a_rule_is_authorised(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $option = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG');
        $quotation = $option->quoteVersion->quotation;

        $this->actingAs($agent)
            ->post(route('quotations.select-quote', $quotation), ['option' => $option->id])
            ->assertRedirect();

        ESignPack::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'version_number' => 1,
            'reference' => 'ESN-RULE-1',
            'status' => ESignPackStatus::Signed,
            'risk_hash' => hash('sha256', 'signed-rule'),
            'snapshot' => ['facts' => ['customer_premium' => '1200.00']],
            'document_ids' => [],
            'created_by' => $agent->id,
        ]);
        $this->rule($brand, $this->scheme($option));

        $shown = app(QuotedCustomerPrice::class)->display($option->fresh());
        $stored = app(QuotedCustomerPrice::class)->forStoredResult($quotation->fresh(), [
            'status' => 'quoted',
            'premium' => '1200.00',
            'insurer' => 'Eridge FC Taxi AGG',
            'scheme' => 'Eridge FC Taxi AGG',
            'scheme_id' => 'EFCA',
        ]);

        $this->assertSame('1200.00', $shown['amount']);
        $this->assertSame('1200.00', $stored['customer_total']);
        $this->assertFalse($stored['excluded']);
        $this->assertSame('1200.00', InsurerQuoteSelection::query()->firstOrFail()->annual_premium);
        $this->assertSame('1200.00', $option->fresh()->total);
    }

    public function test_a_manager_can_draft_duplicate_authorise_and_test_a_rule_without_calling_an_insurer(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('product-manager', $brand, 'Pricing Manager');
        $agent = $this->staff('sales-agent', $brand);
        $option = $this->quote($brand, 'EFCA', 'Eridge FC Taxi AGG');
        $quotation = $option->quoteVersion->quotation;
        Http::fake();

        $this->actingAs($agent)
            ->post(route('pricing.rules.store'), $this->payload())
            ->assertForbidden();

        $this->actingAs($manager)
            ->post(route('pricing.rules.store'), $this->payload())
            ->assertRedirect(route('pricing.index', ['section' => 'rules']));

        $rule = PricingRule::query()->where('name', 'TQ4 draft discount')->firstOrFail();
        $this->assertSame('draft', $rule->status);
        $this->assertNull($rule->approved_at);
        $this->assertSame('1200.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);
        $this->assertTrue(PricingRuleAudit::query()->where('pricing_rule_id', $rule->id)->where('action', 'created')->exists());

        $this->actingAs($manager)
            ->post(route('pricing.rules.test'), [
                'quotation_id' => $quotation->id,
                'rule_id' => $rule->id,
            ])
            ->assertRedirect(route('pricing.index', ['section' => 'rules']));
        Http::assertNothingSent();
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertSame([$this->answers()], $quotation->fresh()->latestVersion->proposal_data['answers']);

        $this->actingAs($manager)
            ->get(route('pricing.index', ['section' => 'rules']))
            ->assertOk()
            ->assertSee('TQ4 draft discount')
            ->assertSee('Test of')
            ->assertSee('postcode district equals TQ4')
            ->assertSee('Not authorised')
            ->assertSee('£1,200.00')
            ->assertSee('Pricing Manager created TQ4 draft discount.');

        $this->actingAs($manager)
            ->post(route('pricing.rules.status', $rule), ['status' => 'active'])
            ->assertRedirect();
        $this->assertSame('1175.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertNotNull($rule->fresh()->approved_at);

        $this->actingAs($manager)
            ->post(route('pricing.rules.duplicate', $rule))
            ->assertRedirect();
        $copy = PricingRule::query()->where('name', 'Copy of TQ4 draft discount')->firstOrFail();
        $this->assertSame('draft', $copy->status);
        $this->assertSame('1175.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);

        $this->actingAs($manager)
            ->post(route('pricing.rules.status', $rule), ['status' => 'paused'])
            ->assertRedirect();
        $this->assertSame('1200.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);
        $this->assertTrue(PricingRuleAudit::query()->where('pricing_rule_id', $rule->id)->where('action', 'activated')->exists());
        $this->assertTrue(PricingRuleAudit::query()->where('pricing_rule_id', $rule->id)->where('action', 'paused')->exists());
        $this->assertTrue(PricingRuleAudit::query()->where('pricing_rule_id', $copy->id)->where('action', 'duplicated')->exists());

        $referral = $this->payload([
            'name' => 'Torbay draft referral',
            'rule_type' => 'licensing_referral',
            'condition_field' => 'licensing_authority',
            'condition_operator' => 'eq',
            'condition_value' => 'Torbay',
            'action' => 'refer',
            'calculation_basis' => '',
            'adjustment_value' => '',
            'funding_source' => '',
            'permitted_limit' => '',
            'rationale' => 'Too short',
            'status' => 'active',
        ]);
        $this->actingAs($manager)
            ->post(route('pricing.rules.store'), $referral)
            ->assertSessionHasErrors('rule');
        $this->assertNull(PricingRule::query()->where('name', 'Torbay draft referral')->first());
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function quote(
        Brand $brand,
        string $scheme,
        string $name,
        ?Quotation $quotation = null,
        array $answers = [],
    ): InsurerQuoteOption {
        if (! $quotation instanceof Quotation) {
            $suffix = strtoupper(substr(sha1($brand->code.$scheme.uniqid('', true)), 0, 8));
            $customer = Customer::query()->create([
                'brand_id' => $brand->id,
                'legal_entity_id' => $brand->legal_entity_id,
                'type' => 'individual',
                'reference' => 'CUS-RUL-'.$suffix,
                'status' => 'active',
                'display_name' => 'Rule Customer',
            ]);
            $quotation = Quotation::query()->create([
                'brand_id' => $brand->id,
                'legal_entity_id' => $brand->legal_entity_id,
                'customer_id' => $customer->id,
                'product_id' => Product::query()->where('code', 'taxi')->firstOrFail()->id,
                'reference' => 'QTE-RUL-'.$suffix,
                'status' => 'draft',
                'source' => 'agent',
                'inception_date' => '2026-12-01',
                'currency' => 'GBP',
            ]);
            $quotation->versions()->create([
                'version_number' => 1,
                'status' => 'draft',
                'proposal_data' => ['answers' => [$this->answers($answers)]],
            ]);
        }

        return $quotation->fresh()->latestVersion->options()->create([
            'status' => 'quoted',
            'outcome' => InsurerOutcome::Quoted,
            'provider' => 'nvt',
            'result_source' => 'uat',
            'gross_premium' => '1200.00',
            'ipt' => '144.00',
            'total' => '1200.00',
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
     * @return array<string, mixed>
     */
    private function answers(array $overrides = []): array
    {
        return [
            'postcode' => 'TQ4 7AB',
            'date_of_birth' => '2004-06-01',
            'licensing_authority' => 'Torbay',
            'year' => '2010',
            ...$overrides,
        ];
    }

    private function scheme(InsurerQuoteOption $option): ProviderScheme
    {
        $option->loadMissing('quoteVersion.quotation.product');
        $quotation = $option->quoteVersion->quotation;
        $response = $option->response_data;

        return ProviderScheme::query()->firstOrCreate(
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
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function rule(Brand $brand, ProviderScheme $scheme, array $overrides = []): PricingRule
    {
        return PricingRule::query()->create([
            'brand_id' => $brand->id,
            'provider_scheme_id' => $scheme->id,
            'product_code' => 'taxi',
            'name' => 'TQ4 discount',
            'rule_type' => 'postcode_discount',
            'status' => 'active',
            'priority' => 10,
            'condition_field' => 'postcode_district',
            'condition_operator' => 'eq',
            'condition_value' => 'TQ4',
            'action' => 'discount',
            'calculation_basis' => 'amount',
            'adjustment_value' => '25.00',
            'funding_source' => 'commission',
            'permitted_limit' => '25.00',
            'audience' => 'both',
            'approved_at' => now(),
            ...$overrides,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'TQ4 draft discount',
            'rule_type' => 'postcode_discount',
            'product_code' => 'taxi',
            'provider_scheme_id' => '',
            'status' => 'draft',
            'priority' => 10,
            'effective_from' => '',
            'effective_until' => '',
            'condition_field' => 'postcode_district',
            'condition_operator' => 'eq',
            'condition_value' => 'TQ4',
            'condition_value_to' => '',
            'action' => 'discount',
            'calculation_basis' => 'amount',
            'adjustment_value' => '25.00',
            'funding_source' => 'commission',
            'permitted_limit' => '25.00',
            'rationale' => '',
            'audience' => 'both',
            ...$overrides,
        ];
    }

    private function storeResults(Quotation $quotation, InsurerQuoteOption $option): void
    {
        $response = $option->response_data;
        $proposal = $quotation->latestVersion->proposal_data ?? [];
        $proposal['insurer_results'] = [[
            'status' => 'quoted',
            'premium' => '1200.00',
            'insurer' => $response['insurer_name'],
            'scheme' => $response['scheme'],
            'scheme_id' => $response['scheme_id'],
            'provider' => 'nvt',
            'result_source' => 'uat',
        ]];
        $quotation->latestVersion->proposal_data = $proposal;
        $quotation->latestVersion->save();
    }

    private function staff(string $role, Brand $brand, string $name = 'Rule Agent'): User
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
