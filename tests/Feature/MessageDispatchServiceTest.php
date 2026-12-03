<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Jobs\ProbeDefaultQueue;
use App\Jobs\SendNewsletterEmail;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Services\MessageDispatchService;
use App\Support\SendingQueue;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MessageDispatchServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        NotificationFacade::fake();
    }

    public function test_dispatch_queues_one_send_per_target_subscriber(): void
    {
        $user = User::factory()->create();
        $message = Message::factory()->ready()->create();
        Subscriber::factory()->confirmed()->count(3)->create();
        Subscriber::factory()->create(['status' => 'unsubscribed']);

        $queued = app(MessageDispatchService::class)->dispatch($message);

        $this->assertSame(3, $queued);
        $this->assertSame(MessageStatus::Sending, $message->fresh()->status);
        $this->assertSame(3, $message->sends()->count());
        Queue::assertPushed(SendNewsletterEmail::class, 3);
        // Laravel's default queue: no dedicated queue on a new installation.
        Queue::assertPushed(SendNewsletterEmail::class, fn (SendNewsletterEmail $job): bool => $job->queue === null);
        NotificationFacade::assertSentToTimes($user, SystemNotification::class, 1);
    }

    public function test_dispatch_is_idempotent_for_subscribers_already_queued(): void
    {
        $message = Message::factory()->ready()->create();
        $alreadyQueued = Subscriber::factory()->confirmed()->create();
        Subscriber::factory()->confirmed()->create();
        MessageSend::factory()->create([
            'message_id' => $message->id,
            'subscriber_id' => $alreadyQueued->id,
        ]);

        $queued = app(MessageDispatchService::class)->dispatch($message);

        $this->assertSame(1, $queued);
        $this->assertSame(2, $message->sends()->count());
        $this->assertSame(1, $message->sends()->where('subscriber_id', $alreadyQueued->id)->count());
    }

    public function test_dispatch_without_recipients_leaves_message_untouched(): void
    {
        $tag = Tag::factory()->create();
        $message = Message::factory()->ready()->create();
        $message->tags()->attach($tag->id);
        Subscriber::factory()->confirmed()->create();

        $queued = app(MessageDispatchService::class)->dispatch($message);

        $this->assertSame(0, $queued);
        $this->assertSame(MessageStatus::Ready, $message->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_scheduled_message_without_recipients_returns_to_draft(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->create();
        $message = Message::factory()->create([
            'status' => MessageStatus::Ready,
            'scheduled_at' => now()->subMinute(),
        ]);
        $message->tags()->attach($tag->id);

        $this->artisan('newsletter:send-scheduled')->assertSuccessful();

        $this->assertSame(MessageStatus::Draft, $message->fresh()->status);
        NotificationFacade::assertSentToTimes($user, SystemNotification::class, 1);
        Queue::assertNothingPushed();
    }

    public function test_scheduled_message_is_queued_once(): void
    {
        $message = Message::factory()->create([
            'status' => MessageStatus::Ready,
            'scheduled_at' => now()->subMinute(),
        ]);
        Subscriber::factory()->confirmed()->count(2)->create();

        $this->artisan('newsletter:send-scheduled')->assertSuccessful();
        $this->artisan('newsletter:send-scheduled')->assertSuccessful();

        $this->assertSame(MessageStatus::Sending, $message->fresh()->status);
        $this->assertSame(2, $message->sends()->count());
        Queue::assertPushed(SendNewsletterEmail::class, 2);
    }

    public function test_send_now_without_recipients_warns_and_keeps_message_ready(): void
    {
        $this->actingAs(User::factory()->create());
        $tag = Tag::factory()->create();
        $message = Message::factory()->ready()->create();
        $message->tags()->attach($tag->id);

        $this->post("/messages/{$message->id}/send")
            ->assertRedirect()
            ->assertSessionHas('warning', __('No confirmed subscribers match this message audience.'));

        $this->assertSame(MessageStatus::Ready, $message->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_an_installation_upgraded_from_version_2_keeps_its_queue_until_the_default_one_is_consumed(): void
    {
        Settings::set('sending.queue', 'newsletters');
        $administrator = User::factory()->create();
        $message = Message::factory()->ready()->create();
        Subscriber::factory()->confirmed()->create();

        app(MessageDispatchService::class)->dispatch($message);
        Queue::assertPushedOn('newsletters', SendNewsletterEmail::class);

        // A worker ran the probe on the default queue: sending moves there, administrators are told.
        (new ProbeDefaultQueue)->handle();

        $this->assertNull(SendingQueue::name());
        NotificationFacade::assertSentTo($administrator, SystemNotification::class, fn (SystemNotification $notification): bool => $notification->status === 'success' && str_contains((string) $notification->body, 'newsletters'));

        $second = Message::factory()->ready()->create();
        app(MessageDispatchService::class)->dispatch($second);
        Queue::assertPushed(SendNewsletterEmail::class, fn (SendNewsletterEmail $job): bool => $job->queue === null && $job->messageSendId === $second->sends()->firstOrFail()->id);
    }
}
