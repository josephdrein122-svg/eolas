<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Insurer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Renewal;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InsuranceFoundationTest extends TestCase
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

    public function test_a_demonstration_quotation_and_policy_can_be_created_without_contacting_an_insurer(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->actingAs($alex)->post(route('customers.store'), [
            'type' => 'organisation',
            'organisation_name' => 'North Quay Taxis Ltd',
            'email' => 'office@northquay.example',
        ])->assertRedirect();

        $customer = Customer::query()->where('email', 'office@northquay.example')->firstOrFail();
        $product = Product::query()->where('code', 'taxi')->firstOrFail();
        $insurer = Insurer::query()->where('code', 'DEMO-N')->firstOrFail();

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
        $this->assertSame('manual', $quotation->source);

        $this->actingAs($alex)
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('No live insurer or Open GI transaction has been sent.');

        $this->actingAs($alex)->post(route('policies.store'), [
            'quotation_id' => $quotation->id,
            'insurer_id' => $insurer->id,
            'gross_premium' => '1240.00',
            'ipt' => '148.80',
            'fees' => '35.00',
        ])->assertRedirect();

        $policy = InsurancePolicy::query()->where('customer_id', $customer->id)->firstOrFail();

        $this->actingAs($alex)
            ->get(route('customers.show', ['customer' => $customer, 'tab' => 'quotes']))
            ->assertOk()
            ->assertSee($quotation->reference);
        $this->actingAs($alex)
            ->get(route('customers.show', ['customer' => $customer, 'tab' => 'policies']))
            ->assertOk()
            ->assertSee($policy->policy_number);

        $this->actingAs($alex)
            ->get(route('policies.show', $policy))
            ->assertOk()
            ->assertSee('No live insurer, Open GI, payment or cancellation has been triggered.');
    }

    public function test_the_renewal_horizon_opens_a_renewal_once(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->actingAs($alex)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Helen',
            'last_name' => 'Cartwright',
        ]);

        $customer = Customer::query()->where('last_name', 'Cartwright')->firstOrFail();
        $product = Product::query()->where('code', 'taxi')->firstOrFail();
        $insurer = Insurer::query()->where('code', 'DEMO-N')->firstOrFail();

        $this->actingAs($alex)->post(route('policies.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'insurer_id' => $insurer->id,
            'status' => 'live',
            'gross_premium' => '100.00',
            'inception_date' => now()->subMonths(11)->toDateString(),
            'expiry_date' => now()->addDays(20)->toDateString(),
        ]);

        $policy = InsurancePolicy::query()->where('customer_id', $customer->id)->firstOrFail();
        Renewal::query()->where('policy_id', $policy->id)->delete();

        $this->artisan('renewals:horizon')->assertSuccessful();
        $this->artisan('renewals:horizon')->assertSuccessful();

        $this->assertSame(1, Renewal::withoutGlobalScopes()->where('policy_id', $policy->id)->count());
    }
}
