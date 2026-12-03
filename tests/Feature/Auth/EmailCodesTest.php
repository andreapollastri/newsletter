<?php

namespace Tests\Feature\Auth;

use App\Mail\SignInCode;
use App\Models\Activity;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * Codes by email as second factor: asked for after the password, switched on from Account → Security.
 */
class EmailCodesTest extends TestCase
{
    use RefreshDatabase;

    private const string PASSWORD = 'Secret-Passw0rd!';

    private function userWithEmailCodes(): User
    {
        $user = User::factory()->create(['email' => 'ada@example.com', 'password' => self::PASSWORD]);
        $user->forceFill(['email_two_factor_at' => now()])->save();

        return $user;
    }

    /**
     * The codes sent so far, oldest first.
     *
     * @return list<string>
     */
    private function sentCodes(): array
    {
        return Mail::sent(SignInCode::class)->map(fn (SignInCode $mail): string => $mail->code)->values()->all();
    }

    private function wrongCode(string $code): string
    {
        return $code === '000000' ? '111111' : '000000';
    }

    public function test_a_code_sent_by_email_is_asked_for_after_the_password(): void
    {
        Mail::fake();
        $user = $this->userWithEmailCodes();

        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD])->assertRedirect('/email-code');
        $this->assertGuest();
        Mail::assertSent(SignInCode::class, fn (SignInCode $mail): bool => $mail->hasTo('ada@example.com') && preg_match('/^\d{6}$/', $mail->code) === 1);

        $this->get('/email-code')->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/email-code')->where('email', 'a•••@example.com')->where('pending', true));

        $this->post('/email-code', ['code' => $this->sentCodes()[0]])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, Activity::query()->where('event', 'auth.login')->count());
    }

    public function test_the_code_page_is_closed_to_whoever_did_not_type_the_password(): void
    {
        $this->userWithEmailCodes();

        $this->get('/email-code')->assertRedirect('/login');
        $this->post('/email-code', ['code' => '123456'])->assertRedirect('/login');
        $this->post('/email-code/resend')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_a_wrong_code_is_refused_and_the_fifth_sends_back_to_the_password(): void
    {
        Mail::fake();
        $user = $this->userWithEmailCodes();
        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD]);
        $code = $this->sentCodes()[0];

        foreach (range(1, 4) as $attempt) {
            $this->post('/email-code', ['code' => $this->wrongCode($code)])->assertSessionHasErrors(['code' => 'The code is not right.']);
        }
        $this->post('/email-code', ['code' => $this->wrongCode($code)])->assertRedirect('/login')->assertSessionHasErrors('email');

        // The right code came too late: the password is asked for again.
        $this->post('/email-code', ['code' => $code])->assertRedirect('/login');
        $this->assertGuest();
        $this->assertSame(5, Activity::query()->where('event', 'auth.two-factor-failed')->where('subject_id', $user->id)->count());
    }

    public function test_the_code_expires_after_ten_minutes(): void
    {
        Mail::fake();
        $this->userWithEmailCodes();
        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD]);

        $this->travel(11)->minutes();

        $this->post('/email-code', ['code' => $this->sentCodes()[0]])->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_a_new_code_replaces_the_one_before(): void
    {
        Mail::fake();
        $user = $this->userWithEmailCodes();
        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD]);

        $this->post('/email-code/resend')->assertRedirect('/email-code')->assertSessionHas('status');

        [$first, $second] = $this->sentCodes();
        // Two random codes are the same once in a million: only then the first one still works.
        if ($first !== $second) {
            $this->post('/email-code', ['code' => $first])->assertSessionHasErrors('code');
        }
        $this->post('/email-code', ['code' => $second])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_only_five_codes_are_sent_in_a_quarter_of_an_hour(): void
    {
        Mail::fake();
        $this->userWithEmailCodes();
        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD]);

        foreach (range(1, 4) as $request) {
            $this->post('/email-code/resend')->assertSessionHasNoErrors();
        }
        $this->post('/email-code/resend')->assertSessionHasErrors(['code' => 'Too many codes were asked for. Try again in a few minutes.']);
        Mail::assertSentCount(5);

        // Signing in again does not get round the limit.
        $this->flushSession();
        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        Mail::assertSentCount(5);

        $this->travel(16)->minutes();
        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD])->assertRedirect('/email-code');
        Mail::assertSentCount(6);
    }

    public function test_ten_wrong_codes_in_an_hour_lock_the_codes_whatever_the_session(): void
    {
        Mail::fake();
        $this->userWithEmailCodes();

        foreach (range(1, 2) as $signIn) {
            $this->flushSession();
            $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD])->assertRedirect('/email-code');
            $wrong = $this->wrongCode($this->sentCodes()[$signIn - 1]);
            foreach (range(1, 5) as $attempt) {
                $this->post('/email-code', ['code' => $wrong]);
            }
        }

        $this->flushSession();
        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD])->assertRedirect('/email-code');
        $this->post('/email-code', ['code' => $this->sentCodes()[2]])->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_the_authenticator_app_is_asked_first_and_the_email_is_the_way_in_without_it(): void
    {
        Mail::fake();
        $user = $this->userWithEmailCodes();
        $user->forceFill(['two_factor_secret' => Crypt::encrypt((new Google2FA)->generateSecretKey()), 'two_factor_confirmed_at' => now()])->save();

        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD])->assertRedirect('/two-factor-challenge');
        Mail::assertNothingSent();
        $this->get('/two-factor-challenge')->assertInertia(fn (Assert $page) => $page->component('auth/two-factor-challenge')->where('emailCodes', true));

        $this->post('/email-code/resend')->assertRedirect('/email-code');
        $this->post('/email-code', ['code' => $this->sentCodes()[0]])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_email_is_not_offered_to_whoever_only_has_the_authenticator_app(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'ada@example.com', 'password' => self::PASSWORD]);
        $user->forceFill(['two_factor_secret' => Crypt::encrypt((new Google2FA)->generateSecretKey()), 'two_factor_confirmed_at' => now()])->save();

        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD])->assertRedirect('/two-factor-challenge');
        $this->get('/two-factor-challenge')->assertInertia(fn (Assert $page) => $page->where('emailCodes', false));

        $this->post('/email-code/resend')->assertRedirect('/login');
        Mail::assertNothingSent();
    }

    public function test_a_person_suspended_between_the_password_and_the_code_stays_out(): void
    {
        Mail::fake();
        $user = $this->userWithEmailCodes();
        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD]);

        $user->forceFill(['suspended_at' => now()])->save();

        $this->post('/email-code', ['code' => $this->sentCodes()[0]])->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_codes_by_email_are_switched_on_with_a_code_from_the_mailbox(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $this->post('/account/email-codes')->assertSessionHas('success');
        Mail::assertSent(SignInCode::class, fn (SignInCode $mail): bool => $mail->hasTo('ada@example.com'));
        $code = $this->sentCodes()[0];

        $this->put('/account/email-codes', ['code' => $this->wrongCode($code)])->assertSessionHasErrors(['code' => 'The code is not right.']);
        $this->assertFalse($user->fresh()->usesEmailCodes());

        $this->put('/account/email-codes', ['code' => $code])->assertSessionHasNoErrors();
        $this->assertTrue($user->fresh()->usesEmailCodes());
        $this->assertSame(1, Activity::query()->where('event', 'auth.email-codes-enabled')->count());
        $this->get('/account/security')->assertInertia(fn (Assert $page) => $page->where('emailCodes.enabled', true)->where('emailCodes.email', 'ada@example.com'));
    }

    public function test_switching_on_codes_by_email_lifts_the_hold_of_a_required_second_factor(): void
    {
        Mail::fake();
        Settings::set('security.require_two_factor', true);
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/')->assertRedirect('/account/security');

        $this->post('/account/email-codes')->assertSessionHas('success');
        $this->put('/account/email-codes', ['code' => $this->sentCodes()[0]])->assertSessionHasNoErrors();

        $this->get('/')->assertOk();
    }

    public function test_codes_by_email_are_switched_off_and_the_password_is_enough_again(): void
    {
        Mail::fake();
        $user = $this->userWithEmailCodes();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $this->delete('/account/email-codes')->assertSessionHas('success');

        $this->assertFalse($user->fresh()->usesEmailCodes());
        $this->assertSame(1, Activity::query()->where('event', 'auth.email-codes-disabled')->count());

        $this->post('/logout');
        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD])->assertRedirect('/');
        Mail::assertNothingSent();
    }

    public function test_managing_codes_by_email_asks_for_the_password_again(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->post('/account/email-codes')->assertRedirect('/user/confirm-password');
        $this->put('/account/email-codes', ['code' => '123456'])->assertRedirect('/user/confirm-password');
        $this->delete('/account/email-codes')->assertRedirect('/user/confirm-password');

        Mail::assertNothingSent();
        $this->assertFalse($user->fresh()->usesEmailCodes());
    }

    public function test_a_mail_server_that_is_down_is_said_and_reported_instead_of_breaking_the_page(): void
    {
        Exceptions::fake();
        $this->userWithEmailCodes();
        Mail::shouldReceive('to')->andThrow(new TransportException('Connection refused'));

        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD])
            ->assertRedirect()
            ->assertSessionHasErrors(['email' => 'The code could not be sent. Try again in a while, or ask an Administrator.']);

        $this->assertGuest();
        $this->get('/email-code')->assertRedirect('/login');
        Exceptions::assertReported(TransportException::class);
    }

    public function test_the_code_is_written_in_the_language_of_the_person(): void
    {
        Mail::fake();
        $user = $this->userWithEmailCodes();
        $user->forceFill(['locale' => 'it'])->save();

        $this->post('/login', ['email' => 'ada@example.com', 'password' => self::PASSWORD]);

        Mail::assertSent(SignInCode::class, fn (SignInCode $mail): bool => $mail->locale === 'it');
    }
}
