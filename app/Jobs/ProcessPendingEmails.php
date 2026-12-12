<?php

namespace App\Jobs;

use App\Enums\MessageStatus;
use App\Models\Message;
use App\Models\MessageSend;
use App\Services\MailProviders;
use App\Services\MessageCompletionService;
use App\Support\SendingQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessPendingEmails implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /**
     * Create a new job instance.
     */
    public function __construct()
    {
        // The queue the workers consume: a queue of its own would need a worker of its own.
        $this->onQueue(SendingQueue::name());
    }

    /**
     * Execute the job.
     */
    public function handle(MessageCompletionService $completionService, MailProviders $providers): void
    {
        // Every provider is paused or out of credits: the sends wait here, instead of going round
        // the queue for nothing. They are queued again on the first run after one is back.
        $waiting = $providers->inUse() && ! $providers->canSendNow();

        $pendingSends = $waiting ? collect() : MessageSend::query()
            ->whereNull('sent_at')
            ->whereNull('failed_at')
            ->whereHas('message', fn ($message) => $message->where('status', '!=', MessageStatus::Paused))
            ->with(['message', 'subscriber'])
            ->get();

        foreach ($pendingSends as $messageSend) {
            try {
                SendNewsletterEmail::dispatch($messageSend->id)->onQueue(SendingQueue::name());
            } catch (\Exception $e) {
                $messageSend->update([
                    'failed_at' => now(),
                    'error_message' => 'Failed to queue: '.$e->getMessage(),
                ]);
            }
        }

        Message::query()
            ->where('status', MessageStatus::Sending)
            ->get()
            ->each(fn (Message $message) => $completionService->completeIfFinished($message));
    }
}
