<?php

namespace Tests\Feature\Auth;

use App\Models\Activity;
use App\Models\User;
use App\Notifications\UserInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * People are invited by email and choose their own password; administrators never type one for them.
 */
class InvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 200)]);
    }

    private function invite(): array
    {
        $this->actingAs(User::factory()->create());
        $this->post('/users', ['name' => 'Grace Hopper', 'email' => 'grace@example.com', 'role' => 'Manager', 'locale' => 'it'])->assertSessionHasNoErrors();
        $this->post('/logout');

        $user = User::query()->where('email', 'grace@example.com')->firstOrFail();
        $url = null;
        Notification::assertSentTo($user, UserInvitation::class, function (UserInvitation $notification) use ($user, &$url): bool {
            $url = $notification->toMail($user)->actionUrl;

            return true;
        });

        return [$user, $url];
    }

    public function test_an_administrator_invites_a_person_who_chooses_a_password(): void
    {
        [$user, $url] = $this->invite();

        $this->assertTrue($user->hasPendingInvitation());
        $this->assertTrue($user->isManager());
        $this->assertSame('it', $user->locale);

        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/accept-invitation')->where('email', 'grace@example.com'));

        $this->post($url, ['password' => 'weak', 'password_confirmation' => 'weak'])->assertSessionHasErrors('password');
        $this->post($url, ['password' => 'Ch0sen-By-Grace!', 'password_confirmation' => 'Ch0sen-By-Grace!'])->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $user->refresh();
        $this->assertFalse($user->hasPendingInvitation());
        $this->assertTrue(Hash::check('Ch0sen-By-Grace!', $user->password));
        $this->assertSame(1, Activity::query()->where('event', 'users.invited')->count());
        $this->assertSame(1, Activity::query()->where('event', 'auth.invitation-accepted')->count());
    }

    public function test_an_invitation_works_once(): void
    {
        [, $url] = $this->invite();

        $this->post($url, ['password' => 'Ch0sen-By-Grace!', 'password_confirmation' => 'Ch0sen-By-Grace!'])->assertRedirect('/');
        $this->post('/logout');

        $this->get($url)->assertForbidden();
    }

    public function test_a_tampered_or_expired_link_is_refused(): void
    {
        [, $url] = $this->invite();

        $this->get(str_replace('signature=', 'signature=0', $url))->assertForbidden();

        $this->travel(8)->days();
        $this->get($url)->assertForbidden();
    }

    public function test_an_invited_person_cannot_sign_in_before_accepting(): void
    {
        $this->invite();

        $this->post('/login', ['email' => 'grace@example.com', 'password' => ''])->assertSessionHasErrors();
        $this->post('/login', ['email' => 'grace@example.com', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_an_invitation_can_be_sent_again_and_the_old_link_stops_working(): void
    {
        [$user, $first] = $this->invite();

        $this->actingAs(User::factory()->create());
        $this->post("/users/{$user->id}/invitation")->assertSessionHasNoErrors();
        $this->post('/logout');

        $this->get($first)->assertForbidden();
        Notification::assertSentToTimes($user, UserInvitation::class, 2);
    }
}
