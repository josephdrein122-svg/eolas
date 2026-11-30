<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Brand;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class UserManagementTest extends TestCase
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

    public function test_an_administrator_can_update_a_user_from_the_modal_and_send_a_reset_link(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $administrator = $this->staff('super-administrator', $brand);
        $agent = $this->staff('sales-agent', $brand);
        $role = Role::query()->where('slug', 'sales-agent')->firstOrFail();
        $team = Team::query()->create([
            'brand_id' => $brand->id,
            'name' => 'Account handlers',
            'code' => 'HANDLERS',
        ]);

        $this->actingAs($agent)->put(route('users.update', $administrator), [
            'name' => 'Not allowed',
            'email' => $administrator->email,
            'status' => 'active',
            'role_id' => $role->id,
            'brand_ids' => [$brand->id],
        ])->assertForbidden();

        $this->actingAs($administrator)->get(route('users.index'))
            ->assertOk()
            ->assertSee('Manage')
            ->assertSee('Email a password reset link')
            ->assertSee('This form does not set a password.');

        $this->actingAs($administrator)->put(route('users.update', $agent), [
            'name' => 'Updated Agent',
            'email' => 'updated.agent@example.com',
            'job_title' => 'Account handler',
            'status' => 'active',
            'role_id' => $role->id,
            'brand_ids' => [$brand->id],
            'team_ids' => [$team->id],
        ])->assertRedirect()->assertSessionHas('status', 'User updated.');

        $agent->refresh();
        $this->assertSame('Updated Agent', $agent->name);
        $this->assertSame('updated.agent@example.com', $agent->email);
        $this->assertSame('Account handler', $agent->job_title);
        $this->assertTrue($agent->teams()->whereKey($team->id)->exists());
        $this->assertTrue($agent->brands()->whereKey($brand->id)->exists());
        $this->assertTrue(Activity::query()->where('event', 'user.updated')->where('subject_id', $agent->id)->exists());

        $this->actingAs($administrator)->put(route('users.update', $administrator), [
            'name' => $administrator->name,
            'email' => $administrator->email,
            'status' => 'inactive',
            'role_id' => Role::query()->where('slug', 'super-administrator')->firstOrFail()->id,
            'brand_ids' => [$brand->id],
        ])->assertSessionHasErrors('status');
        $this->assertSame('active', $administrator->fresh()->status);

        Notification::fake();

        $this->actingAs($administrator)->post(route('users.password-reset', $agent))
            ->assertRedirect()
            ->assertSessionHas('status', 'A password reset link was sent.');

        Notification::assertSentTo($agent, ResetPassword::class);
        $this->assertTrue(Activity::query()->where('event', 'user.password_reset_requested')->where('subject_id', $agent->id)->exists());
    }

    public function test_create_user_offers_operational_roles_and_brand_cards(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $administrator = $this->staff('super-administrator', $brand);

        $html = $this->actingAs($administrator)->get(route('users.index'))->assertOk()->getContent();
        preg_match('/data-create-user.*data-create-roles.*?<\/select>/s', $html, $roles);

        $this->assertNotEmpty($roles);
        $this->assertStringContainsString('Sales Agent', $roles[0]);
        $this->assertStringContainsString('Trainee', $roles[0]);
        $this->assertStringContainsString('Team Leader', $roles[0]);
        $this->assertStringContainsString('Department Head', $roles[0]);
        $this->assertStringContainsString('Customer Services', $roles[0]);
        $this->assertStringContainsString('Finance', $roles[0]);
        $this->assertStringContainsString('Compliance', $roles[0]);
        $this->assertStringContainsString('Manager', $roles[0]);
        $this->assertStringContainsString('Director', $roles[0]);
        $this->assertStringContainsString('Underwriter', $roles[0]);
        $this->assertStringContainsString('Claims Handler', $roles[0]);
        $this->assertStringNotContainsString('Branch Manager', $roles[0]);
        $this->assertStringNotContainsString('Group Administrator', $roles[0]);
        $this->assertStringNotContainsString('Product Manager', $roles[0]);
        $this->assertStringNotContainsString('Read Only', $roles[0]);
        $this->assertStringNotContainsString('Sales Manager', $roles[0]);
        preg_match('/data-user-role.*?<\/select>/s', $html, $editRoles);
        $this->assertNotEmpty($editRoles);
        $this->assertStringContainsString('Manager', $editRoles[0]);
        $this->assertStringContainsString('Runs sales for the brands they can access, and can add staff.', $editRoles[0]);
        $this->assertStringNotContainsString('Branch Manager', $editRoles[0]);
        $this->assertStringNotContainsString('Sales Manager', $editRoles[0]);
        $this->assertStringNotContainsString('Product Manager', $editRoles[0]);
        $this->assertStringContainsString('brand-access-card', $html);
        $this->assertStringContainsString('Riviera Insurance', $html);
        $this->assertStringContainsString('All Sport Insurance', $html);
    }

    public function test_a_manager_can_add_a_user_and_an_older_manager_title_cannot_be_assigned(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('manager', $brand);
        $agentRole = Role::query()->where('slug', 'sales-agent')->firstOrFail();
        $branchManager = Role::query()->where('slug', 'branch-manager')->firstOrFail();

        $this->actingAs($manager)->get(route('users.index'))
            ->assertOk()
            ->assertSee('Create user');

        $this->actingAs($manager)->post(route('users.store'), [
            'name' => 'New Sales Agent',
            'email' => 'new.agent@example.com',
            'password' => 'password',
            'job_title' => 'Sales',
            'role_id' => $agentRole->id,
            'brand_ids' => [$brand->id],
        ])->assertRedirect();

        $created = User::query()->where('email', 'new.agent@example.com')->first();
        $this->assertNotNull($created);
        $this->assertTrue($created->roles()->whereKey($agentRole->id)->exists());

        $this->actingAs($manager)->post(route('users.store'), [
            'name' => 'Old Title',
            'email' => 'old.title@example.com',
            'password' => 'password',
            'role_id' => $branchManager->id,
            'brand_ids' => [$brand->id],
        ])->assertSessionHasErrors('role_id');
        $this->assertNull(User::query()->where('email', 'old.title@example.com')->first());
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
