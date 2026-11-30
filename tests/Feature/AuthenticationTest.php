<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
        ]);
        cache()->flush();
    }

    public function test_staff_can_sign_in_with_a_hashed_password(): void
    {
        $user = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $this->assertTrue(Hash::check('password', $user->password));

        $this->post('/login', [
            'email' => 'sam.patel@eolas.test',
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);

        $this->post('/logout')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_unknown_credentials_are_rejected(): void
    {
        $this->from('/login')->post('/login', [
            'email' => 'sam.patel@eolas.test',
            'password' => 'wrong-password',
        ])->assertRedirect('/login')->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_login_attempts_are_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/login', [
                'email' => 'sam.patel@eolas.test',
                'password' => 'wrong-password',
            ])->assertRedirect();
        }

        $this->post('/login', [
            'email' => 'sam.patel@eolas.test',
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }

    public function test_the_sign_in_page_does_not_show_demonstration_passwords(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertDontSee('Password for each')
            ->assertDontSee('sam.patel@eolas.test')
            ->assertDontSee('Local testing account');

        $this->app['env'] = 'local';
        $this->get('/login')
            ->assertOk()
            ->assertSee('alex.morgan@eolas.test')
            ->assertDontSee('Local testing account')
            ->assertSee('value="'.config('eolas.demo_password').'"', false);

        $this->app['env'] = 'production';
        $this->get('/login')
            ->assertOk()
            ->assertDontSee('alex.morgan@eolas.test')
            ->assertDontSee('Local testing account');
    }

    public function test_seeded_demonstration_accounts_cannot_sign_in_outside_local_development(): void
    {
        $user = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $user->forceFill(['password' => 'test-login-passphrase'])->save();
        $this->app['env'] = 'production';
        $this->get('/login');

        $this->post('/login', [
            '_token' => session()->token(),
            'email' => 'sam.patel@eolas.test',
            'password' => 'test-login-passphrase',
        ])->assertRedirect('/login')->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_multi_factor_authentication_must_pass_before_a_session_is_created(): void
    {
        $google2fa = new Google2FA;
        $secret = $google2fa->generateSecretKey();
        $user = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $user->forceFill([
            'mfa_secret' => $secret,
            'mfa_confirmed_at' => now(),
            'mfa_recovery_codes' => [hash('sha256', 'RECOVERYCODE')],
        ])->save();

        $this->post('/login', [
            'email' => 'sam.patel@eolas.test',
            'password' => 'password',
        ])->assertRedirect(route('mfa.challenge'));

        $this->assertGuest();

        $this->post('/two-factor-challenge', [
            'code' => $google2fa->getCurrentOtp($secret),
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_recovery_code_can_be_used_once(): void
    {
        $user = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $user->forceFill([
            'mfa_secret' => (new Google2FA)->generateSecretKey(),
            'mfa_confirmed_at' => now(),
            'mfa_recovery_codes' => [hash('sha256', 'RECOVERYCODE')],
        ])->save();

        $this->post('/login', [
            'email' => 'sam.patel@eolas.test',
            'password' => 'password',
        ]);

        $this->post('/two-factor-challenge', [
            'code' => 'RECOVERY-CODE',
        ])->assertRedirect(route('dashboard'));

        $this->assertSame([], $user->fresh()->mfa_recovery_codes);
    }
}
