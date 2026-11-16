<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NvtPrivateCarProbeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
        ]);
    }

    public function test_the_page_shows_the_stored_private_car_codes_and_does_not_call_nvt(): void
    {
        $admin = $this->staff();

        $this->actingAs($admin)->get(route('dev.nvt-private-car'))
            ->assertOk()
            ->assertSee('&quot;Product&quot;: &quot;MV&quot;', false)
            ->assertSee('&quot;Source&quot;: &quot;GCTM&quot;', false)
            ->assertSee('&quot;VehicleType&quot;: &quot;PC&quot;', false)
            ->assertSee('Opening it does not contact NVT');

        Http::assertNothingSent();
    }

    public function test_taxi_product_tx_is_refused_before_a_request(): void
    {
        config([
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'nvt-user',
            'integrations.providers.nvt.password' => 'nvt-secret',
            'integrations.providers.nvt.endpoints.uat.quote' => 'https://nvt.test/NewBusinessQuote',
        ]);
        $admin = $this->staff();
        $json = json_encode([
            'Product' => 'TX',
            'Source' => 'FQT',
            'Vehicles' => [['VehicleType' => 'TX']],
        ]);

        $this->actingAs($admin)->post(route('dev.nvt-private-car.store'), ['payload' => $json])
            ->assertOk()
            ->assertSee('Taxi product TX');

        Http::assertNothingSent();
    }

    public function test_a_completed_non_taxi_payload_is_posted_to_the_quote_url(): void
    {
        config([
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'nvt-user',
            'integrations.providers.nvt.password' => 'nvt-secret',
            'integrations.providers.nvt.endpoints.uat.quote' => 'https://nvt.test/NewBusinessQuote',
        ]);
        Http::fake([
            'https://nvt.test/NewBusinessQuote' => Http::response(['Status' => 'Complete', 'Premium' => '100.00'], 200),
        ]);
        $admin = $this->staff();
        $json = json_encode([
            'Product' => 'CONFIRMED-PRIVATE',
            'Source' => 'CONFIRMED-SOURCE',
            'Vehicles' => [['VehicleType' => 'CONFIRMED-TYPE', 'VehicleABI' => '32133641']],
        ]);

        $this->actingAs($admin)->post(route('dev.nvt-private-car.store'), ['payload' => $json])
            ->assertOk()
            ->assertSee('NVT response 200')
            ->assertSee('100.00');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://nvt.test/NewBusinessQuote'
            && $request['Product'] === 'CONFIRMED-PRIVATE'
            && $request['Vehicles'][0]['VehicleType'] === 'CONFIRMED-TYPE'
            && $request['Source'] === 'CONFIRMED-SOURCE'
            && str_starts_with($request->header('Authorization')[0] ?? '', 'Basic '));
    }

    private function staff(): User
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $user = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach(
            Role::query()->where('slug', 'super-administrator')->firstOrFail()->id,
            ['brand_scope' => $brand->id],
        );

        return $user;
    }
}
