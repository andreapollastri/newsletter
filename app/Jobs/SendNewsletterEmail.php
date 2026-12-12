<?php

namespace App\Jobs;

use App\Enums\MessageStatus;
use App\Mail\NewsletterMail;
use App\Mail\NoProviderAvailable;
use App\Mail\RecipientRejected;
use App\Models\MessageSend;
use App\Services\DeliveryEvents;
use App\Services\EmailRateLimiter;
use App\Services\MailProviders;
use App\Services\MessageCompletionService;
use App\Services\MessageRenderer;
use App\Support\SendingQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends the email of one recipient.
 *
 * - One job per send at a time (it is unique by the id of the send): queueing a send that is
 *   already on its way does nothing, so the pending sends can be queued again at any time without
 *   piling up jobs.
 * - Going back to the queue is not a failure: a send held back by the rate limits is released as
 *   many times as it takes. Only real failures are counted, and after three the send is failed.
 * - With no provider able to take it (all paused or out of credits) the job ends and the send
 *   stays pending: ProcessPendingEmails queues it again once a provider is back.
 */
class SendNewsletterEmail implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Attempts are not counted (see `$maxExceptions`): a release for the rate limits is one. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $backoff = 60;

    /**
     * How long a send counts as "on its way" at most. A job lost on the way — a queue emptied by
     * hand — frees its send after this; `newsletter:process-pending --force` does it at once.
     */
    public int $uniqueFor = 259200;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public string $messageSendId
    ) {
        $this->onQueue(SendingQueue::name());
    }

    public function uniqueId(): string
    {
        return $this->messageSendId;
    }

    /**
     * A send that has already gone out is never repeated, and nothing leaves while the message is
     * paused: the send stays pending until it is resumed.
     */
    public function handle(EmailRateLimiter $rateLimiter, MessageCompletionService $completionService, MessageRenderer $renderer, MailProviders $providers): void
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

            $mailer = $providers->newsletterMailer();

            // No provider can take it now: it waits, without using up the rate limits.
            if ($mailer === MailProviders::MAILER && ! $providers->canSendNow()) {
                $this->waitForAProvider($messageSend);

                return;
            }

            // Rate limit exceeded: requeue with delay (no send, counters not incremented for this attempt).
            $rateLimitCheck = $rateLimiter->attempt();

            if (! $rateLimitCheck['allowed']) {
                $this->release(max(1, (int) ($rateLimitCheck['retry_after'] ?? 60)));

                return;
            }

            $this->send($messageSend, $renderer, $mailer);
        } finally {
            $lock->release();
        }

        $completionService->completeIfFinished($messageSend->message);
    }

    /**
     * The job is over for good — three failures, or a worker that kept timing out: the send is
     * failed, so that its message can come to an end. A job queued before 3.3 that only ran out of
     * attempts while waiting for the rate limits is not a failure: its send stays pending.
     */
    public function failed(?Throwable $exception): void
    {
        if ($exception instanceof MaxAttemptsExceededException && ! $exception instanceof TimeoutExceededException) {
            return;
        }

        $messageSend = MessageSend::with('message')->find($this->messageSendId);

        if ($messageSend === null || $messageSend->sent_at !== null) {
            return;
        }

        if ($messageSend->failed_at === null) {
            $messageSend->update(['failed_at' => now(), 'error_message' => mb_substr((string) $exception?->getMessage(), 0, 2000)]);
        }

        if ($messageSend->message !== null) {
            app(MessageCompletionService::class)->completeIfFinished($messageSend->message);
        }
    }

    private function send(MessageSend $messageSend, MessageRenderer $renderer, ?string $mailer): void
    {
        try {
            $email = $renderer->forSend($messageSend);

            Mail::mailer($mailer)->to($messageSend->subscriber->email)->send(new NewsletterMail(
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
        } catch (NoProviderAvailable) {
            // Every provider became unavailable in the meantime.
            $this->waitForAProvider($messageSend);
        } catch (RecipientRejected $rejected) {
            // The address itself was refused: a bounce, recorded as one. Trying again would not help.
            $messageSend->update(['failed_at' => now(), 'error_message' => mb_substr($rejected->getMessage(), 0, 2000)]);
            app(DeliveryEvents::class)->bounced($messageSend, true, $rejected->getMessage());
        } catch (Throwable $e) {
            $messageSend->update(['failed_at' => now(), 'error_message' => mb_substr($e->getMessage(), 0, 2000)]);

            throw $e;
        }
    }

    /**
     * The send stays pending — also one that failed while the providers were going down — and the
     * pending sends are queued again as soon as a provider can take them.
     */
    private function waitForAProvider(MessageSend $messageSend): void
    {
        if ($messageSend->failed_at !== null) {
            $messageSend->update(['failed_at' => null]);
        }

        ProcessPendingEmails::expectWaitingSends();
    }
}
