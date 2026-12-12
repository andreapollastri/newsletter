<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Mail\SubscriptionConfirmation;
use App\Models\Activity;
use App\Models\Subscriber;
use App\Models\Suppression;
use App\Models\User;
use App\Services\SubscriberPrivacy;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * What happens when an address on the suppression list signs up again (issue #33): the person
 * receives the confirmation email and, by following it, takes the address off the list — unless
 * the organisation keeps that reason of suppression for good.
 */
class SuppressionComingBackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Settings::set('subscribe.public', true);
    }

    private function suppress(string $email, string $reason): void
    {
        app(SubscriberPrivacy::class)->suppress($email, $reason);
        Subscriber::factory()->unsubscribed()->create(['email' => $email]);
    }

    public function test_by_default_signing_up_again_and_confirming_takes_the_address_off_the_list(): void
    {
        Mail::fake();
        $this->suppress('ada@example.com', Suppression::COMPLAINT);

        $this->post(route('subscribe.store'), ['email' => 'ada@example.com'])->assertViewIs('subscribe.pending');

        Mail::assertSent(SubscriptionConfirmation::class, fn (SubscriptionConfirmation $mail): bool => $mail->hasTo('ada@example.com'));
        $this->assertTrue(app(SubscriberPrivacy::class)->isSuppressed('ada@example.com'), 'still on the list until the link is followed');

        $subscriber = Subscriber::query()->where('email', 'ada@example.com')->sole();
        $this->get(route('subscribe.confirm', $subscriber->confirmation_token))->assertViewIs('subscribe.confirmed');

        $this->assertSame(SubscriberStatus::Confirmed, $subscriber->refresh()->status);
        $this->assertFalse(app(SubscriberPrivacy::class)->isSuppressed('ada@example.com'));
        $this->assertTrue(Activity::query()->where('event', 'suppression.lifted')->exists());
    }

    public function test_a_reason_kept_for_good_sends_nothing_and_answers_like_any_sign_up(): void
    {
        Mail::fake();
        $this->actingAs(User::factory()->create());
        $this->put('/suppression/coming-back', ['reasons' => [Suppression::ERASED, Suppression::COMPLAINT]])->assertSessionHas('success');
        auth()->logout();

        $this->suppress('trap@example.com', Suppression::MANUAL);
        $this->suppress('changed-mind@example.com', Suppression::COMPLAINT);

        $this->post(route('subscribe.store'), ['email' => 'trap@example.com'])->assertViewIs('subscribe.pending');
        $this->post(route('subscribe.store'), ['email' => 'changed-mind@example.com'])->assertViewIs('subscribe.pending');

        Mail::assertSent(SubscriptionConfirmation::class, 1);
        Mail::assertSent(SubscriptionConfirmation::class, fn (SubscriptionConfirmation $mail): bool => $mail->hasTo('changed-mind@example.com'));
        $this->assertSame(SubscriberStatus::Unsubscribed, Subscriber::query()->where('email', 'trap@example.com')->sole()->status);
        $this->assertTrue(app(SubscriberPrivacy::class)->isSuppressed('trap@example.com'));
    }

    public function test_a_link_sent_before_the_address_was_blocked_for_good_no_longer_works(): void
    {
        $subscriber = Subscriber::factory()->pending()->create(['email' => 'late@example.com']);
        app(SubscriberPrivacy::class)->suppress('late@example.com', Suppression::MANUAL);
        $this->actingAs(User::factory()->create())->put('/suppression/coming-back', ['reasons' => []]);

        $this->get(route('subscribe.confirm', $subscriber->confirmation_token))->assertViewIs('subscribe.invalid-token');

        $this->assertSame(SubscriberStatus::Pending, $subscriber->refresh()->status);
    }

    public function test_the_page_shows_the_choice_and_whether_an_address_can_come_back(): void
    {
        $this->actingAs(User::factory()->create());
        app(SubscriberPrivacy::class)->suppress('trap@example.com', Suppression::MANUAL);
        $this->put('/suppression/coming-back', ['reasons' => [Suppression::ERASED, 'nonsense']])->assertSessionHasErrors('reasons.1');
        $this->put('/suppression/coming-back', ['reasons' => [Suppression::ERASED]])->assertSessionHas('success');

        $this->get('/suppression?check=trap@example.com')->assertInertia(fn (Assert $page) => $page
            ->where('comingBack', [Suppression::ERASED])
            ->where('check.suppressed', true)
            ->where('check.can_come_back', false));

        $this->actingAs(User::factory()->editor()->create())->put('/suppression/coming-back', ['reasons' => []])->assertForbidden();
    }
}
