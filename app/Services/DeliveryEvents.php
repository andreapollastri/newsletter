<?php

namespace App\Services;

use App\Enums\SubscriberStatus;
use App\Models\Bounce;
use App\Models\MessageSend;
use App\Models\Suppression;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * What a mail provider reports about an email after it has left: delivered, bounced, marked as spam.
 * Every report is applied once, however many times the provider repeats it.
 */
class DeliveryEvents
{
    public function __construct(private readonly SubscriberPrivacy $privacy) {}

    /**
     * The send a provider's message id belongs to.
     */
    public function find(?string $providerMessageId): ?MessageSend
    {
        $id = trim((string) $providerMessageId, " <>\t\r\n");

        return $id === '' ? null : MessageSend::query()->where('provider_message_id', $id)->first();
    }

    public function delivered(MessageSend $send, ?CarbonInterface $at = null): void
    {
        MessageSend::query()->whereKey($send->id)->whereNull('delivered_at')->update(['delivered_at' => $at ?? now()]);
    }

    /**
     * A bounce is recorded once per send, and whatever was counted as an open or a click of that send
     * is discarded: it was a machine reading the returned message. Only a permanent failure — the
     * address does not exist — takes the person off the list.
     */
    public function bounced(MessageSend $send, bool $permanent, string $detail = ''): void
    {
        DB::transaction(function () use ($send, $permanent, $detail): void {
            $locked = MessageSend::query()->lockForUpdate()->with('subscriber')->find($send->id);

            if ($locked === null || $locked->subscriber === null) {
                return;
            }

            if (! Bounce::query()->where('message_send_id', $locked->id)->exists()) {
                Bounce::create([
                    'message_send_id' => $locked->id,
                    'email' => $locked->subscriber->email,
                    'type' => $permanent ? 'hard' : 'soft',
                    'raw_message' => mb_substr($detail, 0, 5000) ?: null,
                    'detected_at' => now(),
                ]);

                $locked->discardEngagementTracking();
            }

            if ($permanent && $locked->subscriber->status !== SubscriberStatus::Bounced) {
                $locked->subscriber->update(['status' => SubscriberStatus::Bounced]);
            }
        });
    }

    /**
     * The person told their mail program that this is spam. They are unsubscribed and their address
     * goes on the suppression list: nobody can add it again, only they can come back.
     */
    public function complained(MessageSend $send): void
    {
        $updated = MessageSend::query()->whereKey($send->id)->whereNull('complained_at')->update(['complained_at' => now()]);
        $subscriber = $send->subscriber;

        if ($updated === 0 || $subscriber === null) {
            return;
        }

        if ($subscriber->status !== SubscriberStatus::Unsubscribed) {
            $subscriber->update([
                'status' => SubscriberStatus::Unsubscribed,
                'unsubscribed_at' => now(),
                'unsubscribed_from_message_id' => $send->message_id,
                'unsubscribe_reason' => 'complaint',
            ]);
        }

        $this->privacy->suppress($subscriber->email, Suppression::COMPLAINT);
    }
}
