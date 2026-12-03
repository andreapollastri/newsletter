<?php

namespace App\Services;

use App\Enums\MessageStatus;
use App\Models\Message;
use App\Models\MessageSend;
use App\Notifications\SystemNotification;

class MessageCompletionService
{
    /**
     * Mark a message as sent when every recipient row is terminal (sent or failed).
     *
     * Returns true when this call performed the transition (avoids duplicate notifications
     * when multiple workers finish the last sends concurrently).
     */
    public function completeIfFinished(Message $message): bool
    {
        // While an A/B test is undecided the message is not over: most of the audience is still to come.
        if ($message->isTestingVariants()) {
            return false;
        }

        // An automation's message is never over: tomorrow somebody else reaches that step.
        if ($message->is_automated) {
            return false;
        }

        $pendingSends = MessageSend::query()
            ->where('message_id', $message->id)
            ->whereNull('sent_at')
            ->whereNull('failed_at')
            ->count();

        if ($pendingSends > 0) {
            return false;
        }

        $sentSends = MessageSend::query()
            ->where('message_id', $message->id)
            ->whereNotNull('sent_at')
            ->count();

        $failedSends = MessageSend::query()
            ->where('message_id', $message->id)
            ->whereNotNull('failed_at')
            ->count();

        if (($sentSends + $failedSends) === 0) {
            return false;
        }

        $updated = Message::query()
            ->whereKey($message->id)
            ->where('status', '!=', MessageStatus::Sent)
            ->update([
                'status' => MessageStatus::Sent,
                'sent_at' => now(),
            ]);

        if ($updated === 0) {
            return false;
        }

        $message->refresh();

        SystemNotification::toEveryone(
            'Sending completed',
            'Message ":subject" sent to :sent recipients (:failed failed).',
            ['subject' => $message->subject, 'sent' => $sentSends, 'failed' => $failedSends],
            'success',
            route('messages.show', $message, false),
        );

        $message->purgeSendsForTestingAudience();

        return true;
    }
}
