<?php

namespace App\Services;

use App\Enums\MessageStatus;
use App\Jobs\SendNewsletterEmail;
use App\Models\Message;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Notifications\SystemNotification;
use Illuminate\Database\Eloquent\Builder;

class MessageDispatchService
{
    /**
     * Subscribers loaded per query while building the send queue.
     */
    private const CHUNK_SIZE = 500;

    /**
     * Move a message to "sending" and queue one SendNewsletterEmail job per target subscriber.
     *
     * Subscribers that already have a send row for this message are skipped, so a repeated call never
     * emails anyone twice. Recipients are streamed in chunks to keep memory flat on large lists.
     * When the audience is empty the message is left untouched and 0 is returned.
     *
     * @return int Number of newly queued sends.
     */
    public function dispatch(Message $message): int
    {
        $alreadyQueued = MessageSend::query()
            ->where('message_id', $message->id)
            ->pluck('subscriber_id')
            ->flip();

        $recipients = $message->targetSubscribers()->select('subscribers.id');

        if ($alreadyQueued->isEmpty() && ! $recipients->clone()->exists()) {
            return 0;
        }

        $message->update(['status' => MessageStatus::Sending]);

        $test = $message->ab_test;

        if (is_array($test) && ($test['winner'] ?? null) === null && $alreadyQueued->isEmpty()) {
            $started = $this->startTest($message, $test, $recipients);

            if ($started !== null) {
                return $started;
            }
        }

        $variant = $message->refresh()->ab_test['winner'] ?? null;
        $queued = 0;

        $recipients
            ->lazyById(self::CHUNK_SIZE, 'subscribers.id', 'id')
            ->reject(fn (Subscriber $subscriber): bool => $alreadyQueued->has($subscriber->id))
            ->each(function (Subscriber $subscriber) use ($message, $variant, &$queued): void {
                $messageSend = MessageSend::create([
                    'message_id' => $message->id,
                    'subscriber_id' => $subscriber->id,
                    'variant' => $variant,
                ]);

                SendNewsletterEmail::dispatch($messageSend->id);
                $queued++;
            });

        if ($queued > 0) {
            SystemNotification::toEveryone(
                'Sending started',
                'Message ":subject" is being sent to :count recipients.',
                ['subject' => $message->subject, 'count' => $queued],
                'success',
                route('messages.show', $message, false),
            );
        }

        return $queued;
    }

    /**
     * Sends the test group of an A/B test: a share of the audience, picked at random and split evenly
     * between the variants. The rest waits for the winner. Too small an audience skips the test:
     * null is returned and the message goes out as it is.
     *
     * @param  array<string, mixed>  $test
     * @param  Builder<Subscriber>  $recipients
     */
    private function startTest(Message $message, array $test, $recipients): ?int
    {
        $keys = ['A', ...array_column($test['variants'], 'key')];
        $perVariant = (int) floor($recipients->clone()->count() * $test['sample_percent'] / 100 / count($keys));

        if ($perVariant < AbTest::MIN_PER_VARIANT) {
            $message->update(['ab_test' => ['winner' => 'A', 'decided_at' => now()->toIso8601String(), 'decided_by' => 'too_small'] + $test]);

            return null;
        }

        $message->update(['ab_test' => ['started_at' => now()->toIso8601String()] + $test]);

        $group = $recipients->clone()->reorder()->inRandomOrder()->limit($perVariant * count($keys))->pluck('subscribers.id');

        foreach ($group->chunk($perVariant)->values() as $index => $ids) {
            foreach ($ids as $subscriberId) {
                SendNewsletterEmail::dispatch(MessageSend::create(['message_id' => $message->id, 'subscriber_id' => $subscriberId, 'variant' => $keys[$index]])->id);
            }
        }

        SystemNotification::toEveryone(
            'A/B test started',
            'Message ":subject": :count recipients are testing :variants subjects.',
            ['subject' => $message->subject, 'count' => $group->count(), 'variants' => count($keys)],
            'success',
            route('messages.show', $message, false),
        );

        return $group->count();
    }

    /**
     * Move a due scheduled message without recipients back to draft so it does not sit in "ready" forever.
     */
    public function returnToDraftWithoutRecipients(Message $message): void
    {
        $message->update(['status' => MessageStatus::Draft]);

        SystemNotification::toEveryone(
            'No recipients',
            'Scheduled message ":subject" matched no confirmed subscribers and was moved back to draft.',
            ['subject' => $message->subject],
            'warning',
            route('messages.edit', $message, false),
        );
    }
}
