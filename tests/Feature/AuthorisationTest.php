<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Customer;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class AuthorisationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
    }

    public function test_a_sales_agent_cannot_open_another_brands_customer(): void
    {
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $owen = Customer::withoutGlobalScopes()->where('email', 'owen.blake@example.com')->firstOrFail();
        $harbour = Brand::query()->where('code', 'HBR')->firstOrFail();

        $this->actingAs($sam)
            ->get(route('customers.show', $owen))
            ->assertNotFound();

        $this->actingAs($sam)
            ->post(route('brand.switch'), ['brand_id' => $harbour->id])
            ->assertForbidden();
    }

    public function test_a_renewals_agent_cannot_open_a_riviera_customer(): void
    {
        $casey = User::query()->where('email', 'casey.brooks@eolas.test')->firstOrFail();
        $helen = Customer::withoutGlobalScopes()->where('email', 'helen.cartwright@example.com')->firstOrFail();

        $this->actingAs($casey)
            ->get(route('customers.show', $helen))
            ->assertNotFound();
    }

    public function test_read_only_staff_cannot_create_customers_and_do_not_see_the_action(): void
    {
        $priya = User::query()->where('email', 'priya.nair@eolas.test')->firstOrFail();

        $this->actingAs($priya)
            ->get(route('customers.index'))
            ->assertOk()
            ->assertDontSee('New customer');

        $this->actingAs($priya)
            ->post(route('customers.store'), [
                'type' => 'individual',
                'first_name' => 'Pat',
                'last_name' => 'Example',
            ])->assertForbidden();
    }

    public function test_permissions_are_enforced_on_administration_routes(): void
    {
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();

        $this->actingAs($sam)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Users & Teams');

        $this->actingAs($sam)
            ->get(route('users.index'))
            ->assertForbidden();
    }

    public function test_a_posted_brand_id_does_not_move_a_customer_to_another_brand(): void
    {
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $harbour = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();

        $this->actingAs($sam)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Isolated',
            'last_name' => 'Record',
            'email' => 'isolated.record@example.com',
            'brand_id' => $harbour->id,
        ])->assertRedirect();

        $customer = Customer::withoutGlobalScopes()->where('email', 'isolated.record@example.com')->firstOrFail();

        $this->assertSame($riviera->id, $customer->brand_id);
        $this->assertSame($riviera->legal_entity_id, $customer->legal_entity_id);
    }

    public function test_switching_brand_hides_the_previous_brands_records(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $helen = Customer::withoutGlobalScopes()->where('email', 'helen.cartwright@example.com')->firstOrFail();
        $owen = Customer::withoutGlobalScopes()->where('email', 'owen.blake@example.com')->firstOrFail();
        $harbour = Brand::query()->where('code', 'HBR')->firstOrFail();

        $this->actingAs($alex)->get(route('customers.show', $helen))->assertOk();

        $this->actingAs($alex)
            ->from(route('customers.show', $helen))
            ->post(route('brand.switch'), ['brand_id' => $harbour->id])
            ->assertRedirect(route('dashboard'));

        $this->actingAs($alex)
            ->get(route('customers.show', $helen))
            ->assertNotFound();

        $this->actingAs($alex)
            ->get(route('customers.show', $owen))
            ->assertOk();

        $this->actingAs($alex)
            ->get(route('customers.index'))
            ->assertOk()
            ->assertSee('Owen Blake')
            ->assertDontSee('Helen Cartwright');
    }

    public function test_a_read_only_user_cannot_edit_a_customer(): void
    {
        $priya = User::query()->where('email', 'priya.nair@eolas.test')->firstOrFail();
        $helen = Customer::withoutGlobalScopes()->where('email', 'helen.cartwright@example.com')->firstOrFail();

        $this->actingAs($priya)->put(route('customers.update', $helen), [
            'type' => 'individual',
            'status' => 'active',
            'first_name' => 'Changed',
            'last_name' => 'Cartwright',
        ])->assertForbidden();

        $this->assertSame('Helen', $helen->fresh()->first_name);
    }

    public function test_demonstration_data_is_not_seeded_for_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(RuntimeException::class);

        (new DatabaseSeeder)->run();
    }
}
