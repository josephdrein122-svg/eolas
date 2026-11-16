<?php

namespace Tests\Feature;

use App\Enums\RuleStatus;
use App\Models\Brand;
use App\Models\CommercialRule;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Insurer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Scheme;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CommercialRulesTest extends TestCase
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

    public function test_a_sales_agent_cannot_draft_rules_and_a_reader_cannot_publish(): void
    {
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $priya = User::query()->where('email', 'priya.nair@eolas.test')->firstOrFail();
        $product = Product::query()->where('code', 'taxi')->firstOrFail();

        $this->actingAs($sam)->post(route('product-control.rules.store', $product), [
            'kind' => 'broker_fee',
            'name' => 'Agent fee',
            'value' => '10',
        ])->assertForbidden();

        $this->actingAs($priya)
            ->get(route('product-control.show', ['product' => $product, 'tab' => 'pricing']))
            ->assertOk()
            ->assertDontSee('New rule');

        $this->actingAs($priya)->post(route('product-control.rules.store', $product), [
            'kind' => 'broker_fee',
            'name' => 'Reader fee',
            'value' => '10',
        ])->assertForbidden();
    }

    public function test_a_capped_discount_is_previewed_without_changing_a_premium_or_policy(): void
    {
        Http::fake();
        $product = Product::query()->where('code', 'taxi')->firstOrFail();
        $insurer = Insurer::query()->where('code', 'DEMO-N')->firstOrFail();
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->actingAs($alex)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Rule',
            'last_name' => 'Customer',
            'email' => 'rule.customer@example.test',
        ])->assertRedirect();
        $customer = Customer::query()->where('email', 'rule.customer@example.test')->firstOrFail();
        InsurancePolicy::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'insurer_id' => $insurer->id,
            'policy_number' => 'POL-RULE-1',
            'status' => 'live',
            'inception_date' => now()->toDateString(),
            'expiry_date' => now()->addYear()->toDateString(),
        ]);

        $this->publishRule($product, [
            'kind' => 'percentage_discount',
            'name' => 'Taxi ten percent',
            'value' => '10',
            'maximum_amount' => '25',
            'approval_evidence' => 'Manager instruction on the product file.',
            'effective_from' => now()->toDateString(),
        ]);

        $this->actingAs($alex)->post(route('product-control.simulation', $product), [
            'sample_amount' => '1000',
        ])->assertRedirect();

        $this->actingAs($alex)
            ->get(route('product-control.show', ['product' => $product, 'tab' => 'simulation']))
            ->assertOk()
            ->assertSee('£25.00')
            ->assertSee('The insurer premium is unchanged.');

        $this->actingAs($alex)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
            'expiry_date' => now()->addYear()->toDateString(),
            'insurer_id' => $insurer->id,
            'gross_premium' => '1240.00',
            'ipt' => '0.00',
            'fees' => '0.00',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame('1240.00', number_format((float) $quotation->latestVersion->total, 2, '.', ''));
        $this->assertFalse($quotation->latestVersion->proposal_data['commercial_configuration']['insurer_premium_changed']);
        $this->assertNotSame('none', $quotation->latestVersion->proposal_data['commercial_configuration']['version']);
        $this->assertSame('live', InsurancePolicy::query()->firstOrFail()->status->value);
        Http::assertNothingSent();

        $this->actingAs($alex)
            ->get(route('product-control.show', ['product' => $product, 'tab' => 'history']))
            ->assertOk()
            ->assertSee('rule.publish');
    }

    public function test_overlapping_discounts_are_rejected_and_a_future_rule_does_not_apply_today(): void
    {
        $product = Product::query()->where('code', 'taxi')->firstOrFail();
        $this->publishRule($product, [
            'kind' => 'fixed_discount',
            'name' => 'Current fixed discount',
            'value' => '15',
            'effective_from' => now()->toDateString(),
            'effective_until' => now()->addMonth()->toDateString(),
        ]);

        $nia = User::query()->where('email', 'nia.cole@eolas.test')->firstOrFail();
        $this->actingAs($nia)->post(route('product-control.rules.store', $product), [
            'kind' => 'fixed_discount',
            'name' => 'Second fixed discount',
            'value' => '5',
            'effective_from' => now()->toDateString(),
        ])->assertRedirect();
        $second = CommercialRule::query()->where('name', 'Second fixed discount')->firstOrFail();
        $this->actingAs($nia)->post(route('commercial-rules.validate', $second))->assertSessionHasErrors('rule');
        $this->assertSame(RuleStatus::Draft, $second->fresh()->status);

        $this->publishRule($product, [
            'kind' => 'broker_fee',
            'name' => 'Future broker fee',
            'value' => '40',
            'effective_from' => now()->addDay()->toDateString(),
        ]);
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $this->actingAs($alex)->post(route('product-control.simulation', $product), [
            'sample_amount' => '100',
        ])->assertRedirect();
        $this->actingAs($alex)
            ->get(route('product-control.show', ['product' => $product, 'tab' => 'simulation']))
            ->assertOk()
            ->assertDontSee('Future broker fee');
    }

    public function test_a_scheme_fee_overrides_a_brand_fee_and_a_postcode_district_overrides_an_area(): void
    {
        $product = Product::query()->where('code', 'taxi')->firstOrFail();
        $scheme = Scheme::query()->where('product_id', $product->id)->firstOrFail();
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->publishRule($product, [
            'kind' => 'broker_fee',
            'name' => 'Brand broker fee',
            'value' => '20',
            'brand_wide' => '1',
        ]);
        $this->publishRule($product, [
            'kind' => 'broker_fee',
            'name' => 'Scheme broker fee',
            'value' => '35',
            'scheme_id' => $scheme->id,
            'insurer_id' => $scheme->insurer_id,
        ]);

        $this->actingAs($alex)->post(route('product-control.simulation', $product), [
            'scheme_id' => $scheme->id,
            'insurer_id' => $scheme->insurer_id,
            'sample_amount' => '100',
        ])->assertRedirect();
        $this->actingAs($alex)
            ->get(route('product-control.show', ['product' => $product, 'tab' => 'simulation']))
            ->assertOk()
            ->assertSee('Scheme broker fee')
            ->assertSee('£35.00')
            ->assertSee('It overrides a broader setting.');

        $this->publishRule($product, [
            'kind' => 'postcode',
            'name' => 'Brighton area refer',
            'postcode_scope' => 'area',
            'postcode_pattern' => 'BN',
            'outcome' => 'refer',
            'approval_evidence' => 'Distribution review.',
        ]);
        $this->publishRule($product, [
            'kind' => 'postcode',
            'name' => 'BN1 excluded',
            'postcode_scope' => 'district',
            'postcode_pattern' => 'BN1',
            'outcome' => 'excluded',
            'approval_evidence' => 'Distribution review.',
        ]);

        $this->actingAs($alex)->post(route('product-control.simulation', $product), [
            'postcode' => 'BN1 1AA',
        ])->assertRedirect();
        $this->actingAs($alex)
            ->get(route('product-control.show', ['product' => $product, 'tab' => 'simulation']))
            ->assertOk()
            ->assertSee('BN1 excluded')
            ->assertSee('Excluded');

        $this->actingAs($alex)->post(route('product-control.simulation', $product), [
            'postcode' => 'PO1 1AA',
        ])->assertRedirect();
        $this->actingAs($alex)
            ->get(route('product-control.show', ['product' => $product, 'tab' => 'simulation']))
            ->assertOk()
            ->assertDontSee('BN1 excluded');
    }

    public function test_a_replacement_version_supersedes_the_previous_rule_and_an_insurer_discount_is_not_applied(): void
    {
        Http::fake();
        $product = Product::query()->where('code', 'taxi')->firstOrFail();
        $insurer = Insurer::query()->where('code', 'DEMO-N')->firstOrFail();
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $original = $this->publishRule($product, [
            'kind' => 'broker_fee',
            'name' => 'Original broker fee',
            'value' => '20',
        ]);

        $replacement = $this->publishRule($product, [
            'kind' => 'broker_fee',
            'name' => 'Replacement broker fee',
            'value' => '30',
            'replaces_id' => $original->id,
        ]);

        $this->assertSame(RuleStatus::Superseded, $original->fresh()->status);
        $this->assertSame(2, $replacement->version);
        $this->assertSame($original->family_id, $replacement->family_id);

        $this->publishRule($product, [
            'kind' => 'insurer_funded_discount',
            'name' => 'Insurer recorded discount',
            'value' => '10',
            'insurer_id' => $insurer->id,
            'authority_evidence' => 'Insurer email retained on the product file.',
        ]);

        $this->actingAs($alex)->from(route('product-control.show', ['product' => $product, 'tab' => 'insurers']))
            ->post(route('product-control.availability.store', $product), [
                'insurer_id' => $insurer->id,
                'new_business_enabled' => '0',
                'reason' => 'Emergency local stop.',
                'confirmed' => '1',
            ])->assertRedirect();

        $this->actingAs($alex)->post(route('product-control.simulation', $product), [
            'sample_amount' => '1000',
            'insurer_id' => $insurer->id,
        ])->assertRedirect();
        $this->actingAs($alex)
            ->get(route('product-control.show', ['product' => $product, 'tab' => 'simulation']))
            ->assertOk()
            ->assertSee('Replacement broker fee')
            ->assertSee('£30.00')
            ->assertSee('not deducted from an NVT premium')
            ->assertSee('Emergency local stop.')
            ->assertDontSee('Original broker fee');

        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function publishRule(Product $product, array $payload): CommercialRule
    {
        $nia = User::query()->where('email', 'nia.cole@eolas.test')->firstOrFail();
        $jordan = User::query()->where('email', 'jordan.lee@eolas.test')->firstOrFail();
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->actingAs($nia)->post(route('product-control.rules.store', $product), $payload)->assertRedirect();
        $rule = CommercialRule::query()->where('name', $payload['name'])->firstOrFail();
        $this->actingAs($nia)->post(route('commercial-rules.validate', $rule))->assertRedirect();
        $this->actingAs($nia)->post(route('commercial-rules.submit', $rule))->assertRedirect();
        $this->actingAs($nia)->post(route('commercial-rules.approve', $rule))->assertForbidden();
        $this->actingAs($jordan)->post(route('commercial-rules.approve', $rule))->assertRedirect();

        if ($rule->fresh()->needs_compliance) {
            $this->actingAs($jordan)->post(route('commercial-rules.publish', $rule))->assertSessionHasErrors('rule');
            $this->actingAs($alex)->post(route('commercial-rules.compliance', $rule))->assertRedirect();
        }

        $this->actingAs($jordan)->post(route('commercial-rules.publish', $rule))->assertRedirect();

        return $rule->fresh();
    }
}
