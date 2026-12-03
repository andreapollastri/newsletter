<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Whoever owes a second factor — everyone without one, when the organisation requires it — must set up
 * an authenticator app, a passkey or codes by email before going on.
 */
class SecondFactorSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_person_who_owes_a_second_factor_is_held_on_the_security_page(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['two_factor_setup_required' => true])->save();
        $this->actingAs($user);

        $this->get('/')->assertRedirect('/account/security');
        $this->get('/subscribers')->assertRedirect('/account/security');
        $this->get('/account/profile')->assertOk();

        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get('/account/security')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('account/security')->where('twoFactor.required', true)->where('twoFactor.enabled', false));
    }

    public function test_setting_up_an_authenticator_app_lifts_the_hold(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['two_factor_setup_required' => true])->save();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $this->postJson('/user/two-factor-authentication')->assertOk();
        $this->getJson('/user/two-factor-qr-code')->assertOk()->assertJsonStructure(['svg', 'url']);
        $secret = $this->getJson('/user/two-factor-secret-key')->assertOk()->json('secretKey');

        $this->postJson('/user/confirmed-two-factor-authentication', ['code' => '000000'])->assertStatus(422);
        $this->postJson('/user/confirmed-two-factor-authentication', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertOk();

        $user->refresh();
        $this->assertTrue($user->hasEnabledTwoFactorAuthentication());
        $this->assertFalse($user->two_factor_setup_required);
        $this->assertCount(8, $this->getJson('/user/two-factor-recovery-codes')->assertOk()->json());
        $this->get('/')->assertOk();
        $this->assertSame(1, Activity::query()->where('event', 'auth.two-factor-enabled')->count());
    }

    public function test_the_organisation_can_require_a_second_factor_from_everyone(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->get('/')->assertOk();

        Settings::set('security.require_two_factor', true);

        $this->get('/')->assertRedirect('/account/security')->assertSessionHas('warning');
    }

    public function test_nobody_is_held_once_the_organisation_stops_requiring_a_second_factor(): void
    {
        Settings::set('security.require_two_factor', true);
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->get('/')->assertRedirect('/account/security');

        Settings::set('security.require_two_factor', false);

        $this->get('/')->assertOk();
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get('/account/security')
            ->assertInertia(fn (Assert $page) => $page->where('twoFactor.required', false));
    }

    public function test_the_people_page_tells_who_still_owes_a_second_factor(): void
    {
        $admin = User::factory()->create(['name' => 'Ada']);
        $withCodes = User::factory()->create(['name' => 'Bob']);
        $withCodes->forceFill(['email_two_factor_at' => now()])->save();
        $this->actingAs($admin);

        $this->get('/users')->assertInertia(fn (Assert $page) => $page
            ->where('users.data.0.second_factor_required', false)
            ->where('users.data.1.email_codes', true)
            ->where('users.data.1.second_factor_required', false));

        Settings::set('security.require_two_factor', true);
        $admin->forceFill(['email_two_factor_at' => now()])->save();
        User::factory()->create(['name' => 'Cleo']);

        $this->get('/users')->assertInertia(fn (Assert $page) => $page
            ->where('users.data.1.second_factor_required', false)
            ->where('users.data.2.email_codes', false)
            ->where('users.data.2.second_factor_required', true));
    }

    public function test_an_administrator_removes_the_second_factor_of_somebody_who_lost_it(): void
    {
        $administrator = User::factory()->create();
        $person = User::factory()->editor()->create();
        $person->forceFill(['two_factor_secret' => Crypt::encrypt('secret'), 'two_factor_recovery_codes' => Crypt::encrypt('[]'), 'two_factor_confirmed_at' => now(), 'email_two_factor_at' => now()])->save();
        $person->passkeys()->create(['name' => 'Laptop', 'credential_id' => 'credential-1', 'credential' => ['publicKey' => 'x']]);
        $this->actingAs($administrator);

        // Removing somebody's protection asks for the password again.
        $this->post("/users/{$person->id}/second-factor/reset")->assertRedirect('/user/confirm-password');
        $this->assertTrue($person->fresh()->hasSecondFactor());

        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/users/{$person->id}/second-factor/reset")->assertSessionHas('success');

        $person->refresh();
        $this->assertFalse($person->hasEnabledTwoFactorAuthentication());
        $this->assertFalse($person->usesEmailCodes());
        $this->assertSame(0, $person->passkeys()->count());
        $this->assertNull($person->two_factor_recovery_codes);
        $entry = Activity::query()->where('event', 'users.second-factor-reset')->sole();
        $this->assertEquals($person->id, $entry->subject_id);
        $this->assertSame(1, $entry->properties['passkeys_removed']);

        // Not on oneself (Account → Security is the place), and not by who cannot manage people.
        $this->post("/users/{$administrator->id}/second-factor/reset")->assertStatus(422);
        $this->actingAs($person)->withSession(['auth.password_confirmed_at' => time()])->post("/users/{$administrator->id}/second-factor/reset")->assertForbidden();
    }

    public function test_managing_the_second_factor_asks_for_the_password_again(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/account/security')->assertRedirect('/user/confirm-password');
        $this->postJson('/user/two-factor-authentication')->assertStatus(423);
    }
}
