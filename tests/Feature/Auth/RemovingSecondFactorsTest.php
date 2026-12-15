<?php

namespace Tests\Feature\Auth;

use App\Models\Activity;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\RecoveryCode;
use Laravel\Passkeys\Passkey;
use Tests\TestCase;

/**
 * Every second factor set up from Account → Security can be removed from there too: the authenticator
 * app, codes by email and each passkey. "Require a second factor" stays an organisation setting.
 */
class RemovingSecondFactorsTest extends TestCase
{
    use RefreshDatabase;

    private function passkeyOf(User $user, string $name = 'MacBook'): Passkey
    {
        return $user->passkeys()->create(['name' => $name, 'credential_id' => 'credential-'.$name, 'credential' => ['publicKey' => 'x']]);
    }

    private function signedInWithConfirmedPassword(User $user): void
    {
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_a_person_removes_one_of_their_passkeys(): void
    {
        $user = User::factory()->create();
        $passkey = $this->passkeyOf($user);
        $other = $this->passkeyOf($user, 'YubiKey');
        $this->signedInWithConfirmedPassword($user);

        $this->from('/account/security')
            ->delete("/account/passkeys/{$passkey->id}")
            ->assertRedirect('/account/security')
            ->assertSessionHas('success', 'Passkey "MacBook" removed.');

        $this->assertModelMissing($passkey);
        $this->assertModelExists($other);
        $this->assertSame(['passkey' => 'MacBook'], Activity::query()->where('event', 'auth.passkey-removed')->sole()->properties->only('passkey')->all());
    }

    public function test_nobody_removes_the_passkey_of_somebody_else(): void
    {
        $passkey = $this->passkeyOf(User::factory()->create());
        $this->signedInWithConfirmedPassword(User::factory()->create());

        $this->delete("/account/passkeys/{$passkey->id}")->assertNotFound();

        $this->assertModelExists($passkey);
    }

    public function test_removing_a_passkey_asks_for_the_password_again(): void
    {
        $user = User::factory()->create();
        $passkey = $this->passkeyOf($user);

        $this->actingAs($user)->delete("/account/passkeys/{$passkey->id}")->assertRedirect('/user/confirm-password');

        $this->assertModelExists($passkey);
    }

    public function test_every_second_factor_can_be_turned_off_one_after_the_other(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'two_factor_secret' => Crypt::encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => Crypt::encrypt(json_encode([RecoveryCode::generate()])),
            'two_factor_confirmed_at' => now(),
            'email_two_factor_at' => now(),
        ])->save();
        $passkey = $this->passkeyOf($user);
        $this->signedInWithConfirmedPassword($user);

        $this->deleteJson('/user/two-factor-authentication')->assertOk();
        $this->delete('/account/email-codes')->assertSessionHas('success');
        $this->delete("/account/passkeys/{$passkey->id}")->assertSessionHas('success');

        $this->assertFalse($user->fresh()->hasSecondFactor());
        $this->get('/')->assertOk();
    }

    public function test_with_a_second_factor_required_the_last_one_can_be_removed_and_another_is_asked_for(): void
    {
        Settings::set('security.require_two_factor', true);
        $user = User::factory()->create();
        $passkey = $this->passkeyOf($user);
        $this->signedInWithConfirmedPassword($user);

        $this->get('/')->assertOk();

        $this->delete("/account/passkeys/{$passkey->id}")->assertSessionHas('success');

        $this->get('/')->assertRedirect('/account/security');
        $this->get('/account/security')->assertInertia(fn (Assert $page) => $page
            ->where('twoFactor.required', true)
            ->where('secondFactorRequired', true)
            ->where('passkeys', []));
    }

    public function test_the_page_gives_the_browser_what_it_needs_to_keep_the_password_manager_in_step(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com', 'name' => 'Ada Lovelace']);
        $this->passkeyOf($user);
        $this->signedInWithConfirmedPassword($user);

        $this->get('/account/security')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('account/security')
            ->where('passkeys.0.credential_id', 'credential-MacBook')
            ->where('passkeyAccount.rp_id', 'localhost')
            ->where('passkeyAccount.user_id', rtrim(strtr(base64_encode($user->getPasskeyUserHandle()), '+/', '-_'), '='))
            ->where('passkeyAccount.name', 'ada@example.com')
            ->where('passkeyAccount.display_name', 'Ada Lovelace')
            ->where('secondFactorRequired', false));
    }
}
