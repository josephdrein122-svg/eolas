<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Role;
use App\Models\SecurityAlert;
use App\Models\SecurityBlock;
use App\Models\SecurityRule;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityDashboardTest extends TestCase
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

    public function test_repeated_failed_sign_ins_open_an_alert_and_block_the_address(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $administrator = $this->staff('super-administrator', $brand);
        $agent = $this->staff('sales-agent', $brand);
        SecurityRule::query()->where('rule_key', 'failed_login_ip')->update(['threshold_count' => 2]);

        $this->actingAs($agent)->get(route('security.index'))->assertForbidden();
        auth()->logout();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.44'])->post('/login', [
            'email' => $agent->email,
            'password' => 'wrong-password',
        ]);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.44'])->post('/login', [
            'email' => $agent->email,
            'password' => 'wrong-password',
        ]);

        $this->assertTrue(SecurityAlert::query()->where('alert_type', 'failed_login_ip')->where('status', 'OPEN')->exists());
        $this->assertTrue(SecurityBlock::query()->current()->where('ip_address', '203.0.113.44')->exists());

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.44'])->post('/login', [
            'email' => $agent->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->actingAs($administrator)->get(route('security.index', ['period' => '24h']))
            ->assertOk()
            ->assertSee('Security dashboard')
            ->assertSee('High Risk')
            ->assertSee('Repeated failed logins from IP');

        $block = SecurityBlock::query()->where('ip_address', '203.0.113.44')->firstOrFail();
        $this->actingAs($administrator)->post(route('security.blocks.release', $block))->assertRedirect();
        $this->assertFalse($block->fresh()->active);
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
