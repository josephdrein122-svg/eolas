<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IntegrationReadinessTest extends TestCase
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

    public function test_the_readiness_page_is_limited_to_integration_administrators_and_makes_no_call(): void
    {
        config([
            'integrations.providers.getaddress.api_key' => 'server-key-should-not-appear',
            'integrations.providers.nvt.password' => 'uat-secret-should-not-appear',
            'integrations.providers.brooms.licence_key' => 'licence-should-not-appear',
        ]);

        $this->get(route('integrations.index'))->assertRedirect(route('login'));

        $priya = User::query()->where('email', 'priya.nair@eolas.test')->firstOrFail();
        $this->actingAs($priya)
            ->get(route('integrations.index'))
            ->assertOk()
            ->assertDontSee('Ready for an approved test')
            ->assertDontSee('server-key-should-not-appear');

        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $this->actingAs($alex)
            ->get(route('integrations.index'))
            ->assertOk()
            ->assertSee('Ready for an approved test')
            ->assertSee('Address lookup stays switched off')
            ->assertSee('Vehicle lookup stays switched off')
            ->assertSee('NewBusinessQuote stays switched off')
            ->assertSee('Live call made: no')
            ->assertDontSee('server-key-should-not-appear')
            ->assertDontSee('uat-secret-should-not-appear')
            ->assertDontSee('licence-should-not-appear');

        $this->artisan('integrations:readiness')
            ->expectsOutputToContain('ready for approved test: no')
            ->expectsOutputToContain('live call made: no')
            ->assertOk();

        Http::assertNothingSent();
    }
}
