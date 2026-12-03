<?php

namespace Tests\Feature;

use App\Enums\SubscriberStatus;
use App\Mail\SubscriptionConfirmation;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SubscribeControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Public sign-up is off on a new installation: these tests are about it being on.
        Settings::set('subscribe.public', true);
    }

    public function test_can_render_subscription_form(): void
    {
        $this->get(route('subscribe.form'))
            ->assertSuccessful()
            ->assertViewIs('subscribe.form');
    }

    public function test_subscription_creates_pending_subscriber(): void
    {
        Mail::fake();

        $this->post(route('subscribe.store'), [
            'email' => 'test@example.com',
            'name' => 'Test User',
        ])->assertViewIs('subscribe.pending');

        $this->assertDatabaseHas('subscribers', [
            'email' => 'test@example.com',
            'name' => 'Test User',
            'status' => SubscriberStatus::Pending->value,
        ]);
    }

    public function test_subscription_sends_confirmation_email(): void
    {
        Mail::fake();

        $this->post(route('subscribe.store'), [
            'email' => 'test@example.com',
            'name' => 'Test User',
        ]);

        Mail::assertSent(SubscriptionConfirmation::class, function ($mail) {
            return $mail->hasTo('test@example.com')
                && $mail->envelope()->subject === __('Confirm your subscription');
        });
    }

    public function test_confirmation_sets_subscriber_status_to_confirmed(): void
    {
        $subscriber = Subscriber::factory()->pending()->create();

        $this->get(route('subscribe.confirm', $subscriber->confirmation_token))
            ->assertViewIs('subscribe.confirmed');

        $subscriber->refresh();
        $this->assertEquals(SubscriberStatus::Confirmed, $subscriber->status);
        $this->assertNotNull($subscriber->confirmed_at);
        $this->assertNull($subscriber->confirmation_token);
    }

    public function test_invalid_token_shows_error(): void
    {
        $this->get(route('subscribe.confirm', 'invalid-token'))
            ->assertViewIs('subscribe.invalid-token');
    }

    public function test_unsubscribe_shows_confirmation_page(): void
    {
        $subscriber = Subscriber::factory()->confirmed()->create();

        $this->get(route('unsubscribe', $subscriber))
            ->assertViewIs('subscribe.unsubscribe-confirm')
            ->assertViewHas('subscriber');

        // Subscriber should NOT be unsubscribed yet
        $subscriber->refresh();
        $this->assertEquals(SubscriberStatus::Confirmed, $subscriber->status);
        $this->assertNull($subscriber->unsubscribed_at);
    }

    public function test_confirm_unsubscribe_sets_subscriber_status_to_unsubscribed(): void
    {
        $subscriber = Subscriber::factory()->confirmed()->create();

        $this->post(route('unsubscribe.confirm', $subscriber))
            ->assertViewIs('subscribe.unsubscribed');

        $subscriber->refresh();
        $this->assertEquals(SubscriberStatus::Unsubscribed, $subscriber->status);
        $this->assertNotNull($subscriber->unsubscribed_at);
    }

    public function test_already_subscribed_shows_appropriate_message(): void
    {
        Mail::fake();

        $subscriber = Subscriber::factory()->confirmed()->create();

        $this->post(route('subscribe.store'), [
            'email' => $subscriber->email,
            'name' => 'Test User',
        ])->assertViewIs('subscribe.already-subscribed');
    }

    public function test_subscription_requires_valid_email(): void
    {
        $this->post(route('subscribe.store'), [
            'email' => 'invalid-email',
            'name' => 'Test User',
        ])->assertSessionHasErrors('email');
    }

    public function test_subscription_requires_email(): void
    {
        $this->post(route('subscribe.store'), [
            'name' => 'Test User',
        ])->assertSessionHasErrors('email');
    }

    public function test_confirm_unsubscribe_records_the_message_it_came_from(): void
    {
        $messageSend = MessageSend::factory()->sent()->create([
            'subscriber_id' => Subscriber::factory()->confirmed(),
        ]);

        $this->post(route('unsubscribe.confirm', $messageSend->subscriber).'?message_send='.$messageSend->id)
            ->assertViewIs('subscribe.unsubscribed');

        $subscriber = $messageSend->subscriber->fresh();
        $this->assertEquals(SubscriberStatus::Unsubscribed, $subscriber->status);
        $this->assertSame($messageSend->message_id, $subscriber->unsubscribed_from_message_id);
    }

    public function test_one_click_unsubscribe_marks_subscriber_unsubscribed(): void
    {
        $messageSend = MessageSend::factory()->sent()->create([
            'subscriber_id' => Subscriber::factory()->confirmed(),
        ]);

        // RFC 8058: mailbox providers POST "List-Unsubscribe=One-Click" to the List-Unsubscribe URL.
        $this->post(
            route('unsubscribe.oneClick', $messageSend->subscriber).'?message_send='.$messageSend->id,
            ['List-Unsubscribe' => 'One-Click'],
        )->assertNoContent();

        $subscriber = $messageSend->subscriber->fresh();
        $this->assertEquals(SubscriberStatus::Unsubscribed, $subscriber->status);
        $this->assertNotNull($subscriber->unsubscribed_at);
        $this->assertSame($messageSend->message_id, $subscriber->unsubscribed_from_message_id);
    }

    public function test_one_click_unsubscribe_is_idempotent(): void
    {
        $subscriber = Subscriber::factory()->confirmed()->create();

        $this->post(route('unsubscribe.oneClick', $subscriber))->assertNoContent();
        $firstUnsubscribedAt = $subscriber->fresh()->unsubscribed_at;

        $this->travel(1)->hour();
        $this->post(route('unsubscribe.oneClick', $subscriber))->assertNoContent();

        $this->assertEquals($firstUnsubscribedAt, $subscriber->fresh()->unsubscribed_at);
    }

    public function test_one_click_unsubscribe_for_test_sends_returns_no_content(): void
    {
        $this->post(route('unsubscribe.test'), ['List-Unsubscribe' => 'One-Click'])
            ->assertNoContent();
    }

    public function test_subscription_requests_are_rate_limited_per_address(): void
    {
        Mail::fake();

        foreach (range(1, 5) as $attempt) {
            $this->post(route('subscribe.store'), ['email' => 'flood@example.com'])
                ->assertOk();
        }

        $this->post(route('subscribe.store'), ['email' => 'flood@example.com'])
            ->assertTooManyRequests();

        Mail::assertSent(SubscriptionConfirmation::class, 5);
    }
}
