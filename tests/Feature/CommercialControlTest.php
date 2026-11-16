<?php

namespace Tests\Feature;

use App\Enums\AgreementStatus;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Insurer;
use App\Models\InsurerAgreement;
use App\Models\InsurerAvailability;
use App\Models\InsurerInstruction;
use App\Models\InsurerInstructionAcknowledgement;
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

class CommercialControlTest extends TestCase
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

    public function test_a_sales_agent_cannot_open_management_controls(): void
    {
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $product = Product::query()->where('code', 'taxi')->firstOrFail();

        $this->actingAs($sam)->get(route('command-centre.index'))->assertForbidden();
        $this->actingAs($sam)->get(route('product-control.show', $product))->assertForbidden();
        $this->actingAs($sam)->post(route('product-control.agreements.store', $product), [])->assertForbidden();
    }

    public function test_a_read_only_user_can_view_the_command_centre_without_drafting(): void
    {
        $priya = User::query()->where('email', 'priya.nair@eolas.test')->firstOrFail();
        $product = Product::query()->where('code', 'taxi')->firstOrFail();

        $this->actingAs($priya)
            ->get(route('command-centre.index'))
            ->assertOk()
            ->assertSee('No quotations or policies were stored in this period.')
            ->assertSee('It cannot publish a change')
            ->assertSee('No overlapping published rules were found.');

        $this->actingAs($priya)
            ->get(route('product-control.show', ['product' => $product, 'tab' => 'terms']))
            ->assertOk()
            ->assertDontSee('Draft an agreement');

        $this->actingAs($priya)->post(route('product-control.agreements.store', $product), [
            'name' => 'Should not save',
        ])->assertForbidden();
    }

    public function test_a_product_manager_can_review_taxi_insurers_and_suspend_new_business_locally(): void
    {
        Http::fake();
        $nia = User::query()->where('email', 'nia.cole@eolas.test')->firstOrFail();
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $product = Product::query()->where('code', 'taxi')->firstOrFail();
        $insurer = Insurer::query()->where('code', 'DEMO-N')->firstOrFail();
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();

        $this->actingAs($alex)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Local',
            'last_name' => 'Policyholder',
            'email' => 'local.policy@example.test',
        ])->assertRedirect();

        $customer = Customer::query()->where('email', 'local.policy@example.test')->firstOrFail();
        InsurancePolicy::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'insurer_id' => $insurer->id,
            'policy_number' => 'POL-LOCAL-1',
            'status' => 'live',
            'inception_date' => now()->toDateString(),
            'expiry_date' => now()->addYear()->toDateString(),
        ]);

        $this->actingAs($nia)
            ->get(route('product-control.show', ['product' => $product, 'tab' => 'insurers']))
            ->assertOk()
            ->assertSee('Demonstration Insurer North')
            ->assertSee('No local suspension');

        $this->actingAs($nia)
            ->get(route('product-control.show', ['product' => $product, 'tab' => 'schemes']))
            ->assertOk()
            ->assertSee('Taxi demonstration scheme')
            ->assertSee('This screen does not change its rating source.');

        $this->actingAs($nia)->post(route('product-control.availability.store', $product), [
            'insurer_id' => $insurer->id,
            'new_business_enabled' => '0',
        ])->assertSessionHasErrors('reason');

        $this->assertSame(0, InsurerAvailability::query()->count());

        $this->actingAs($nia)->post(route('product-control.availability.store', $product), [
            'insurer_id' => $insurer->id,
            'new_business_enabled' => '0',
            'reason' => 'Temporary local suspension while the panel is reviewed.',
            'confirmed' => '1',
        ])->assertRedirect();

        $this->assertFalse(InsurerAvailability::query()->firstOrFail()->new_business_enabled);
        $this->assertSame('active', $insurer->fresh()->status->value);
        $this->assertSame(1, InsurancePolicy::query()->count());
        Http::assertNothingSent();
    }

    public function test_publishing_an_agreement_does_not_change_a_quotation_premium(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $nia = User::query()->where('email', 'nia.cole@eolas.test')->firstOrFail();
        $jordan = User::query()->where('email', 'jordan.lee@eolas.test')->firstOrFail();
        $product = Product::query()->where('code', 'taxi')->firstOrFail();
        $insurer = Insurer::query()->where('code', 'DEMO-N')->firstOrFail();
        $scheme = Scheme::query()->where('product_id', $product->id)->firstOrFail();
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();

        $this->actingAs($alex)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Quoted',
            'last_name' => 'Customer',
            'email' => 'quoted.customer@example.test',
        ])->assertRedirect();

        $customer = Customer::query()->where('email', 'quoted.customer@example.test')->firstOrFail();
        $this->actingAs($alex)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
            'expiry_date' => now()->addYear()->toDateString(),
            'insurer_id' => $insurer->id,
            'gross_premium' => '1240.00',
            'ipt' => '148.80',
            'fees' => '35.00',
            'risk_summary' => 'Demonstration taxi proposal.',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('customer_id', $customer->id)->firstOrFail();
        $total = (string) $quotation->latestVersion->total;

        $this->actingAs($nia)->post(route('product-control.agreements.store', $product), [
            'insurer_id' => $insurer->id,
            'scheme_id' => $scheme->id,
            'category' => 'insurer_funded_discount',
            'name' => 'Recorded scheme discount',
            'authority_source' => 'Insurer email held on the product file.',
            'reference' => 'AGR-1',
            'channel' => 'telephone',
            'transaction_type' => 'new_business',
            'rate_summary' => 'Recorded only. Not sent to NVT.',
            'effective_from' => now()->toDateString(),
            'effective_until' => now()->addMonth()->toDateString(),
        ])->assertRedirect();

        $agreement = InsurerAgreement::query()->where('name', 'Recorded scheme discount')->firstOrFail();
        $this->assertFalse($agreement->applies_to_premium);

        $this->actingAs($nia)->post(route('insurer-agreements.submit', $agreement))->assertRedirect();
        $this->actingAs($nia)->post(route('insurer-agreements.approve', $agreement))->assertForbidden();
        $this->actingAs($jordan)->post(route('insurer-agreements.approve', $agreement))->assertRedirect();
        $this->actingAs($jordan)->post(route('insurer-agreements.publish', $agreement))->assertRedirect();

        $agreement->refresh();
        $this->assertSame(AgreementStatus::Published, $agreement->status);
        $this->assertFalse($agreement->applies_to_premium);
        $this->assertSame('recorded_not_executable', $agreement->execution_state);
        $this->assertSame($total, (string) $quotation->fresh()->latestVersion->total);

        InsurerAgreement::query()->create([
            'brand_id' => $brand->id,
            'product_id' => $product->id,
            'insurer_id' => $insurer->id,
            'category' => 'negotiated_terms',
            'name' => 'Product wide terms',
            'authority_source' => 'Bordereau note.',
            'execution_state' => 'recorded_not_executable',
            'applies_to_premium' => false,
            'status' => AgreementStatus::Published,
            'effective_from' => now()->toDateString(),
            'effective_until' => now()->toDateString(),
            'created_by' => $jordan->id,
        ]);
        InsurerAgreement::query()->create([
            'brand_id' => $brand->id,
            'product_id' => $product->id,
            'insurer_id' => $insurer->id,
            'category' => 'promotion',
            'name' => 'Expired weekend terms',
            'authority_source' => 'Ended last night.',
            'execution_state' => 'recorded_not_executable',
            'applies_to_premium' => false,
            'status' => AgreementStatus::Published,
            'effective_from' => now()->subWeek()->toDateString(),
            'effective_until' => now()->subDay()->toDateString(),
            'created_by' => $jordan->id,
        ]);

        $this->actingAs($jordan)
            ->get(route('product-control.show', ['product' => $product, 'tab' => 'terms']))
            ->assertOk()
            ->assertSee('This record is not sent to NVT')
            ->assertSeeInOrder(['Recorded scheme discount', 'Product wide terms', 'Expired weekend terms'])
            ->assertSee('Outside its effective dates');
    }

    public function test_a_pinned_instruction_can_be_acknowledged_once_from_the_quotation(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $nia = User::query()->where('email', 'nia.cole@eolas.test')->firstOrFail();
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $product = Product::query()->where('code', 'taxi')->firstOrFail();
        $insurer = Insurer::query()->where('code', 'DEMO-N')->firstOrFail();

        $this->actingAs($alex)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Desk',
            'last_name' => 'Customer',
            'email' => 'desk.customer@example.test',
        ])->assertRedirect();

        $customer = Customer::query()->where('email', 'desk.customer@example.test')->firstOrFail();
        $this->actingAs($alex)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
            'expiry_date' => now()->addYear()->toDateString(),
            'insurer_id' => $insurer->id,
            'gross_premium' => '900.00',
            'ipt' => '108.00',
            'fees' => '0.00',
            'risk_summary' => 'Demonstration taxi proposal.',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('customer_id', $customer->id)->firstOrFail();

        $this->actingAs($nia)->post(route('product-control.instructions.store', $product), [
            'category' => 'referral',
            'title' => 'Refer larger fleets',
            'body' => 'Call the insurer before offering a price on a fleet of more than five vehicles.',
            'pinned' => '1',
            'requires_acknowledgement' => '1',
        ])->assertRedirect();

        $this->actingAs($sam)
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Refer larger fleets')
            ->assertSee('does not change the price');

        $instruction = InsurerInstruction::query()->where('title', 'Refer larger fleets')->firstOrFail();
        $this->actingAs($sam)->post(route('insurer-instructions.acknowledge', $instruction))->assertRedirect();
        $this->actingAs($sam)->post(route('insurer-instructions.acknowledge', $instruction))->assertRedirect();

        $this->assertSame(1, InsurerInstructionAcknowledgement::query()->where('user_id', $sam->id)->count());
    }
}
