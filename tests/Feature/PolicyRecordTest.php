<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Insurer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\ReferenceSequence;
use App\Models\Scheme;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PolicyRecordTest extends TestCase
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

    public function test_a_missing_inception_date_returns_to_the_form_without_allocating_a_policy_number(): void
    {
        [$alex, $customer, $product, $insurer] = $this->records();

        $this->actingAs($alex)->from(route('policies.create'))->post(route('policies.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'insurer_id' => $insurer->id,
            'inception_date' => null,
            'expiry_date' => null,
            'quotation_id' => null,
            'gross_premium' => '1000',
            'ipt' => '120',
            'fees' => '50',
        ])->assertRedirect(route('policies.create'))
            ->assertSessionHasErrors(['inception_date' => 'Please enter the policy inception date.']);

        $this->assertSame(0, InsurancePolicy::query()->count());
        $this->assertSame(0, ReferenceSequence::query()->where('type', 'policy')->count());
    }

    public function test_a_manual_policy_keeps_the_entered_dates_and_does_not_become_live_by_default(): void
    {
        [$alex, $customer, $product, $insurer] = $this->records();

        $this->actingAs($alex)->post(route('policies.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'insurer_id' => $insurer->id,
            'inception_date' => '2026-01-01',
            'gross_premium' => '1000',
            'ipt' => '120',
            'fees' => '50',
        ])->assertRedirect();

        $policy = InsurancePolicy::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame('pending', $policy->status->value);
        $this->assertSame('2026-01-01', $policy->inception_date->toDateString());
        $this->assertSame('2026-12-31', $policy->expiry_date->toDateString());
        $this->assertSame(1, ReferenceSequence::query()->where('type', 'policy')->value('current'));

        $this->actingAs($alex)->from(route('policies.create'))->post(route('policies.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'insurer_id' => $insurer->id,
            'inception_date' => '2026-06-01',
            'expiry_date' => '2026-06-01',
            'gross_premium' => '10',
            'ipt' => '1',
            'fees' => '0',
        ])->assertRedirect(route('policies.create'))
            ->assertSessionHasErrors('expiry_date');

        $this->assertSame(1, InsurancePolicy::query()->count());
        $this->assertSame(1, ReferenceSequence::query()->where('type', 'policy')->value('current'));

        $this->actingAs($alex)
            ->get(route('policies.show', $policy))
            ->assertOk()
            ->assertSee('Demonstration policy')
            ->assertSee('No live insurer, Open GI, payment or cancellation has been triggered.')
            ->assertSee($customer->display_name)
            ->assertSee('£1,170.00');

        $this->actingAs($alex)
            ->get(route('customers.show', $customer))
            ->assertOk()
            ->assertSee('Recorded policies')
            ->assertSee($policy->policy_number)
            ->assertSee('New quotation');

        $before = Customer::query()->count();
        $this->actingAs($alex)
            ->get(route('quotations.new', ['customer' => $customer->id, 'product' => 'private_car']))
            ->assertOk()
            ->assertSee($customer->display_name);
        $this->actingAs($alex)->post(route('quotations.new.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
        ])->assertRedirect();

        $this->assertSame($before, Customer::query()->count());
        $this->assertSame($customer->id, Quotation::query()->where('source', 'agent')->firstOrFail()->customer_id);
    }

    public function test_a_scheme_must_belong_to_the_selected_insurer(): void
    {
        [$alex, $customer, $product, $insurer] = $this->records();
        $scheme = Scheme::query()->where('code', 'HOME-DEMO')->firstOrFail();

        $this->actingAs($alex)->from(route('policies.create'))->post(route('policies.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'insurer_id' => $insurer->id,
            'scheme_id' => $scheme->id,
            'inception_date' => '2026-01-01',
            'expiry_date' => '2026-12-31',
            'gross_premium' => '100',
            'ipt' => '12',
            'fees' => '0',
        ])->assertRedirect(route('policies.create'))
            ->assertSessionHasErrors('scheme_id');

        $this->assertSame(0, InsurancePolicy::query()->count());
    }

    /**
     * @return array{0: User, 1: Customer, 2: Product, 3: Insurer}
     */
    private function records(): array
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $this->actingAs($alex)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Nora',
            'last_name' => 'Record',
        ])->assertRedirect();

        return [
            $alex,
            Customer::query()->where('last_name', 'Record')->firstOrFail(),
            Product::query()->where('code', 'taxi')->firstOrFail(),
            Insurer::query()->where('code', 'DEMO-N')->firstOrFail(),
        ];
    }
}
