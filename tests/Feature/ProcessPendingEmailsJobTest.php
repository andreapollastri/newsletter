<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Jobs\ProcessPendingEmails;
use App\Jobs\SendNewsletterEmail;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProcessPendingEmailsJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_dispatches_send_jobs_for_pending_message_sends(): void
    {
        Queue::fake([SendNewsletterEmail::class]);

        $pending = MessageSend::factory()->create([
            'sent_at' => null,
            'failed_at' => null,
        ]);

        MessageSend::factory()->sent()->create();

        $this->app->call([new ProcessPendingEmails, 'handle']);

        Queue::assertPushed(SendNewsletterEmail::class, function (SendNewsletterEmail $job) use ($pending): bool {
            return $job->messageSendId === $pending->id;
        });
    }

    public function test_a_send_with_a_job_on_its_way_is_not_queued_twice_and_the_pass_runs_once_an_hour(): void
    {
        Queue::fake([SendNewsletterEmail::class]);
        MessageSend::factory()->create();

        $this->app->call([new ProcessPendingEmails, 'handle']);
        Queue::assertPushed(SendNewsletterEmail::class, 1);

        // Within the hour nothing is looked at.
        MessageSend::factory()->create();
        $this->app->call([new ProcessPendingEmails, 'handle']);
        Queue::assertPushed(SendNewsletterEmail::class, 1);

        // After it, only the send that has no job yet is queued.
        $this->travel(61)->minutes();
        $this->app->call([new ProcessPendingEmails, 'handle']);
        Queue::assertPushed(SendNewsletterEmail::class, 2);

        // Asked to queue everything again — a queue emptied by hand — it does.
        $this->app->call([new ProcessPendingEmails(now: true, releaseLocks: true), 'handle']);
        Queue::assertPushed(SendNewsletterEmail::class, 4);
    }

    public function test_the_command_queues_the_pass_and_can_force_it(): void
    {
        Queue::fake();

        $this->artisan('newsletter:process-pending')->assertSuccessful();
        Queue::assertNothingPushed();

        MessageSend::factory()->create();
        $this->artisan('newsletter:process-pending')->assertSuccessful();
        Queue::assertPushed(ProcessPendingEmails::class, fn (ProcessPendingEmails $job): bool => ! $job->now && ! $job->releaseLocks);

        $this->artisan('newsletter:process-pending --force')->assertSuccessful();
        Queue::assertPushed(ProcessPendingEmails::class, fn (ProcessPendingEmails $job): bool => $job->now && $job->releaseLocks);
    }

    public function test_it_completes_messages_with_no_pending_sends(): void
    {
        Queue::fake([SendNewsletterEmail::class]);
        User::factory()->create();

        $message = Message::factory()->create([
            'status' => MessageStatus::Sending,
        ]);

        MessageSend::factory()->create([
            'message_id' => $message->id,
            'sent_at' => now(),
            'failed_at' => null,
        ]);

        $this->app->call([new ProcessPendingEmails, 'handle']);

        $message->refresh();
        $this->assertSame(MessageStatus::Sent, $message->status);
        Queue::assertNothingPushed();
    }
}
