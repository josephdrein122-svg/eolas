<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Quotation;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\DemoCustomerJourneySeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class DemoCustomerJourneyTest extends TestCase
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

    public function test_the_demo_journey_refuses_to_run_until_a_development_database_allows_it(): void
    {
        $this->expectException(RuntimeException::class);
        $this->seed(DemoCustomerJourneySeeder::class);
    }

    public function test_the_demo_journey_refuses_production_even_when_the_switch_is_on(): void
    {
        $this->app['env'] = 'production';
        config(['integrations.demo_journey_seed' => true]);

        $this->expectException(RuntimeException::class);
        (new DemoCustomerJourneySeeder)->run();
    }

    public function test_the_demo_journey_creates_fictional_customer_records_without_calling_an_insurer(): void
    {
        config(['integrations.demo_journey_seed' => true]);
        Http::preventStrayRequests();
        Http::fake();

        $this->seed(DemoCustomerJourneySeeder::class);
        $this->seed(DemoCustomerJourneySeeder::class);

        $nora = Customer::withoutGlobalScopes()->where('email', 'nora.pendle@example.com')->firstOrFail();
        $owen = Customer::withoutGlobalScopes()->where('email', 'owen.lapsed@example.com')->firstOrFail();
        $priya = Customer::withoutGlobalScopes()->where('email', 'priya.multi@example.com')->firstOrFail();
        $quinn = Customer::withoutGlobalScopes()->where('email', 'quinn.draft@example.com')->firstOrFail();

        $this->assertSame(1, InsurancePolicy::withoutGlobalScopes()->where('customer_id', $nora->id)->where('status', 'live')->count());
        $this->assertSame(1, InsurancePolicy::withoutGlobalScopes()->where('customer_id', $owen->id)->where('status', 'lapsed')->count());
        $this->assertSame(2, InsurancePolicy::withoutGlobalScopes()->where('customer_id', $priya->id)->count());
        $this->assertSame(1, InsurancePolicy::withoutGlobalScopes()->where('customer_id', $quinn->id)->count());
        $this->assertSame(1, Quotation::withoutGlobalScopes()->where('customer_id', $quinn->id)->where('status', 'draft')->count());
        $this->assertSame(4, Customer::withoutGlobalScopes()->where('email', 'like', '%@example.com')->whereIn('last_name', ['Pendle', 'Lapsed', 'Multi', 'Draft'])->count());
        Http::assertNothingSent();
    }
}
