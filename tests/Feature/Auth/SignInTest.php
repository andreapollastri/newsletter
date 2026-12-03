<?php

namespace Tests\Feature\Auth;

use App\Models\Activity;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SignInTest extends TestCase
{
    use RefreshDatabase;

    private function userWithAuthenticator(string $secret): User
    {
        $user = User::factory()->create(['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!']);
        $user->forceFill([
            'two_factor_secret' => Crypt::encrypt($secret),
            'two_factor_recovery_codes' => Crypt::encrypt(json_encode(['recovery-one', 'recovery-two'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $user;
    }

    public function test_a_person_signs_in_with_email_and_password(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!']);

        $this->post('/login', ['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!'])->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);

        $entry = Activity::query()->where('event', 'auth.login')->firstOrFail();
        $this->assertSame('access', $entry->log_name);
        $this->assertSame('ada@example.com', $entry->causer_label);
        $this->assertSame('127.0.0.1', $entry->ip_address);
    }

    public function test_last_access_follows_the_use_of_the_application_not_only_the_sign_in(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $updatedAt = $user->updated_at;
        $this->assertNull($user->last_login_at);

        // A session that was already open: no sign-in happens, the person just uses the application.
        $this->actingAs($user)->get('/')->assertOk();
        $first = $user->fresh()->last_login_at;
        $this->assertTrue(now()->equalTo($first));

        $this->travel(10)->minutes();
        $this->get('/')->assertOk();
        $this->assertTrue($first->equalTo($user->fresh()->last_login_at));

        $this->travel(10)->minutes();
        $this->get('/')->assertOk();
        $this->assertTrue(now()->equalTo($user->fresh()->last_login_at));
        $this->assertTrue($updatedAt->equalTo($user->fresh()->updated_at));
    }

    public function test_a_wrong_password_is_refused_and_recorded(): void
    {
        User::factory()->create(['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!']);

        $this->post('/login', ['email' => 'ada@example.com', 'password' => 'nope'])->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertSame('ada@example.com', Activity::query()->where('event', 'auth.failed')->firstOrFail()->subject_label);
    }

    public function test_five_wrong_attempts_lock_the_form_for_a_while(): void
    {
        User::factory()->create(['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!']);

        foreach (range(1, 5) as $attempt) {
            $this->post('/login', ['email' => 'ada@example.com', 'password' => 'nope']);
        }

        $this->post('/login', ['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!'])->assertStatus(429);
        $this->assertGuest();
    }

    public function test_a_suspended_account_cannot_sign_in_and_is_signed_out(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!']);
        $this->actingAs($user)->get('/')->assertOk();

        $user->forceFill(['suspended_at' => now()])->save();

        $this->get('/')->assertRedirect('/login');
        $this->assertGuest();
        $this->post('/login', ['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_an_authenticator_code_is_asked_for_after_the_password(): void
    {
        $secret = (new Google2FA)->generateSecretKey();
        $user = $this->userWithAuthenticator($secret);

        $this->post('/login', ['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->get('/two-factor-challenge')->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/two-factor-challenge'));

        $this->post('/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();

        $this->post('/login', ['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!']);
        $this->post('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_recovery_code_signs_in_once(): void
    {
        $user = $this->userWithAuthenticator((new Google2FA)->generateSecretKey());

        $this->post('/login', ['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!']);
        $this->post('/two-factor-challenge', ['recovery_code' => 'recovery-one'])->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertNotContains('recovery-one', $user->fresh()->recoveryCodes());
    }

    public function test_a_forgotten_password_is_reset_from_an_emailed_link(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'ada@example.com']);

        $this->get('/forgot-password')->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/forgot-password'));
        $this->post('/forgot-password', ['email' => 'ada@example.com'])->assertSessionHasNoErrors();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification): bool {
            $this->get("/reset-password/{$notification->token}?email=ada@example.com")
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('auth/reset-password')->where('email', 'ada@example.com'));

            $this->post('/reset-password', [
                'token' => $notification->token,
                'email' => 'ada@example.com',
                'password' => 'Br4nd-New-Passw0rd!',
                'password_confirmation' => 'Br4nd-New-Passw0rd!',
            ])->assertSessionHasNoErrors();

            return true;
        });

        $this->post('/login', ['email' => 'ada@example.com', 'password' => 'Br4nd-New-Passw0rd!'])->assertRedirect('/');
        $this->assertSame(1, Activity::query()->where('event', 'auth.password-reset')->count());
    }

    public function test_signing_out_ends_the_session_and_is_recorded(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/logout')->assertRedirect('/');

        $this->assertGuest();
        $this->assertSame(1, Activity::query()->where('event', 'auth.logout')->count());
    }

    public function test_there_is_no_public_registration(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', ['name' => 'X', 'email' => 'x@example.com', 'password' => 'Secret-Passw0rd!', 'password_confirmation' => 'Secret-Passw0rd!'])->assertNotFound();
    }

    public function test_passkey_sign_in_offers_options_to_guests(): void
    {
        $this->getJson('/passkeys/login/options')->assertOk()->assertJsonStructure(['options' => ['challenge', 'rpId']]);
        $this->get('/.well-known/passkey-endpoints')->assertOk()->assertJsonStructure(['enroll', 'manage']);
    }
}
