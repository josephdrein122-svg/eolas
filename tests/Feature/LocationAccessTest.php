<?php

namespace Tests\Feature;

use App\Models\ApprovedLoginLocation;
use App\Models\Brand;
use App\Models\Role;
use App\Models\User;
use App\Services\Security\ClientAddress;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationAccessTest extends TestCase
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

    public function test_an_administrator_can_approve_a_login_location_and_a_restricted_user_can_only_use_it(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $administrator = $this->staff('super-administrator', $brand);
        $agent = $this->staff('sales-agent', $brand);

        $this->actingAs($administrator)->get(route('users.index'))
            ->assertOk()
            ->assertSee('Approved login locations')
            ->assertSee('Allow sign-in from anywhere');

        $this->actingAs($agent)->post(route('users.locations.store'), [
            'location_name' => 'Exeter office',
            'public_ip' => '203.0.113.10',
            'status' => 'active',
        ])->assertForbidden();

        $agent->forceFill(['requires_approved_location' => true])->save();

        $this->actingAs($administrator)->post(route('users.locations.store'), [
            'location_name' => 'This computer',
            'public_ip' => '127.0.0.1',
            'status' => 'active',
        ])->assertSessionHasErrors('public_ip');

        $this->actingAs($administrator)->post(route('users.locations.store'), [
            'location_name' => 'Exeter office',
            'public_ip' => '203.0.113.10',
            'status' => 'active',
        ])->assertRedirect();

        $this->assertTrue(ApprovedLoginLocation::query()->where('public_ip', '203.0.113.10')->where('status', 'active')->exists());
        auth()->logout();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])->post('/login', [
            'email' => $agent->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])->post('/login', [
            'email' => $agent->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($agent);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])
            ->actingAs($agent)
            ->get(route('dashboard'))
            ->assertRedirect(route('login'));
        $this->assertGuest();

        $this->app->bind(ClientAddress::class, function (): ClientAddress {
            return new class extends ClientAddress
            {
                public function outboundPublic(): string
                {
                    return '203.0.113.10';
                }
            };
        });

        auth()->logout();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->post('/login', [
            'email' => $agent->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($agent);
    }

    private function staff(string $role, Brand $brand): User
    {
        $user = User::factory()->create([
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
