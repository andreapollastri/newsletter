<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * 2.x let people receive their second factor by email. 3.0 does not: whoever relied on it (and
 * everyone, when the organisation requires a second factor) must set up an authenticator app or a
 * passkey before going on. Replaces the test of Filament's email codes.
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

    public function test_managing_the_second_factor_asks_for_the_password_again(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/account/security')->assertRedirect('/user/confirm-password');
        $this->postJson('/user/two-factor-authentication')->assertStatus(423);
    }
}
