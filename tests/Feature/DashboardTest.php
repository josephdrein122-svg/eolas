<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
    }

    public function test_the_dashboard_uses_database_records_and_labels_the_demonstration_data(): void
    {
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();

        $this->actingAs($sam)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('fictitious demonstration data')
            ->assertSee('My tasks')
            ->assertSee('Overdue tasks')
            ->assertSee('North Quay Taxis Ltd')
            ->assertSee('Upcoming renewals')
            ->assertSee('AI Sales Coach')
            ->assertSee('Eòlas Assistant')
            ->assertSee('Sales Coach')
            ->assertSee('brand/riviera.png', false)
            ->assertSee('Ask Eòlas')
            ->assertSee('Find a quotation')
            ->assertDontSee('Broker performance');
    }

    public function test_a_manager_sees_counted_broker_performance_without_an_invented_insight(): void
    {
        $manager = User::query()->where('email', 'jordan.lee@eolas.test')->firstOrFail();

        $this->actingAs($manager)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Broker performance')
            ->assertSee('Written premium')
            ->assertSee('Insurer performance')
            ->assertSee('Agent performance')
            ->assertSee('genuine provider responses')
            ->assertDontSee('AI insight');
    }

    public function test_quick_customer_search_finds_a_customer_in_the_selected_brand(): void
    {
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();

        $this->actingAs($sam)
            ->get(route('customers.index', ['q' => 'Helen']))
            ->assertOk()
            ->assertSee('Helen Cartwright')
            ->assertDontSee('Owen Blake');
    }
}
