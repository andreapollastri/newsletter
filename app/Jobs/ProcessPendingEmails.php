<?php

namespace App\Jobs;

use App\Enums\MessageStatus;
use App\Models\Message;
use App\Models\MessageSend;
use App\Notifications\SystemNotification;
use App\Services\MailProviders;
use App\Services\MessageCompletionService;
use App\Support\SendingQueue;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Queues again the sends that are still pending and have no job on its way, and brings to an end
 * the messages that have nothing left to send. It runs every five minutes and does the work only
 * when there is some:
 *
 * - at once, when sends are known to be waiting for a provider and a provider is back;
 * - once an hour otherwise, as a safety net for jobs lost on the way;
 * - whenever it is asked to (`newsletter:process-pending --force`, "Resume now" on a provider).
 *
 * A send that already has a job is not queued twice: SendNewsletterEmail is unique by send.
 */
class ProcessPendingEmails implements ShouldQueue
{
    use Queueable;

    /** Set by a send that ended waiting for a provider: there is something to queue again. */
    public const string WAITING = 'newsletter:sends-waiting';

    /** Set for an hour by each pass that queued the pending sends again. */
    public const string SWEPT = 'newsletter:sends-swept';

    /** Sends queued by one job; the rest goes to the next one, so that no job runs for minutes. */
    public const int BATCH = 2000;

    public int $tries = 3;

    public int $backoff = 60;

    /**
     * @param  bool  $now  queue the pending sends again without waiting for the hourly pass
     * @param  bool  $releaseLocks  also the sends that still count as "on their way": for jobs lost on the way
     * @param  string|null  $after  where the previous job stopped
     */
    public function __construct(public bool $now = false, public bool $releaseLocks = false, public ?string $after = null)
    {
        // The queue the workers consume: a queue of its own would need a worker of its own.
        $this->onQueue(SendingQueue::name());
    }

    /**
     * A send ended without leaving because no provider could take it. The next pass after a
     * provider is back queues the pending sends again; people are told once in a while.
     */
    public static function expectWaitingSends(): void
    {
        Cache::put(self::WAITING, true, now()->addDays(45));

        if (Cache::add('newsletter:sends-waiting-notice', true, now()->addHours(12))) {
            SystemNotification::toEveryone(
                'Sending is waiting',
                'No mail provider can send right now — all paused or out of credits. The emails wait and leave by themselves as soon as one is available again.',
                [],
                'warning',
                route('settings.sending', [], false),
            );
        }
    }

    public function handle(MessageCompletionService $completionService, MailProviders $providers, CacheRepository $cache): void
    {
        // Every provider is paused or out of credits: the sends wait, and nothing is queued for nothing.
        $waiting = $providers->inUse() && ! $providers->canSendNow();

        if (! $waiting && $this->isDue()) {
            $this->queuePendingSends($cache);
        }

        Message::query()
            ->where('status', MessageStatus::Sending)
            ->get()
            ->each(fn (Message $message) => $completionService->completeIfFinished($message));
    }

    private function isDue(): bool
    {
        $sendsAreWaiting = Cache::pull(self::WAITING) !== null;

        if ($this->now || $sendsAreWaiting) {
            Cache::put(self::SWEPT, true, now()->addHour());

            return true;
        }

        return Cache::add(self::SWEPT, true, now()->addHour());
    }

    private function queuePendingSends(CacheRepository $cache): void
    {
        $queued = 0;

        $pending = MessageSend::query()
            ->whereNull('sent_at')
            ->whereNull('failed_at')
            ->whereHas('message', fn (Builder $message) => $message->where('status', '!=', MessageStatus::Paused))
            ->when($this->after !== null, fn (Builder $sends) => $sends->where('id', '>', $this->after))
            ->select('id')
            ->lazyById(500);

        foreach ($pending as $messageSend) {
            if ($queued === self::BATCH) {
                self::dispatch(true, $this->releaseLocks, $this->after);

                return;
            }

            $job = new SendNewsletterEmail($messageSend->id);

            if ($this->releaseLocks) {
                (new UniqueLock($cache))->release($job);
            }

            dispatch($job);

            $this->after = $messageSend->id;
            $queued++;
        }
    }
}
