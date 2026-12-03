<?php

namespace App\Jobs;

use App\Enums\MessageStatus;
use App\Mail\NewsletterMail;
use App\Models\MessageSend;
use App\Services\EmailRateLimiter;
use App\Services\MessageCompletionService;
use App\Services\MessageRenderer;
use App\Support\SendingQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendNewsletterEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public string $messageSendId
    ) {
        $this->onQueue(SendingQueue::name());
    }

    /**
     * Sends the email of one recipient. A send that has already gone out is never repeated, and
     * nothing leaves while the message is paused: the send stays pending until it is resumed.
     */
    public function handle(EmailRateLimiter $rateLimiter, MessageCompletionService $completionService, MessageRenderer $renderer): void
    {
        $messageSend = MessageSend::with(['message.template', 'message.campaign', 'message.senderIdentity', 'subscriber'])->find($this->messageSendId);

        if (! $messageSend || $messageSend->sent_at !== null || $messageSend->message === null || $messageSend->subscriber === null) {
            return;
        }

        if ($messageSend->message->status === MessageStatus::Paused) {
            return;
        }

        // Two workers can hold the same send (a retry, a resume): only one of them sends it.
        $lock = Cache::lock('newsletter-send:'.$messageSend->id, 600);

        if (! $lock->get()) {
            return;
        }

        try {
            if (MessageSend::query()->whereKey($messageSend->id)->whereNotNull('sent_at')->exists()) {
                return;
            }

            // Rate limit exceeded: requeue with delay (no send, counters not incremented for this attempt).
            $rateLimitCheck = $rateLimiter->attempt();

            if (! $rateLimitCheck['allowed']) {
                $this->release(max(1, (int) ($rateLimitCheck['retry_after'] ?? 60)));

                return;
            }

            $this->send($messageSend, $renderer);
        } finally {
            $lock->release();
        }

        $completionService->completeIfFinished($messageSend->message);
    }

    private function send(MessageSend $messageSend, MessageRenderer $renderer): void
    {
        try {
            $email = $renderer->forSend($messageSend);

            Mail::mailer(config('newsletter.mailer') ?: null)->to($messageSend->subscriber->email)->send(new NewsletterMail(
                $email->subject,
                $email->html,
                $email->unsubscribeUrl,
                $email->text,
                $email->fromName,
                $email->fromEmail,
                $email->replyTo,
                $messageSend->id,
            ));

            $messageSend->update(['sent_at' => now(), 'failed_at' => null, 'error_message' => null]);
        } catch (Throwable $e) {
            $messageSend->update(['failed_at' => now(), 'error_message' => mb_substr($e->getMessage(), 0, 2000)]);

            throw $e;
        }
    }
}
