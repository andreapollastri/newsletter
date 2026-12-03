<?php

namespace App\Services;

use App\Models\Bounce;
use App\Models\Consent;
use App\Models\MessageClick;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Models\Subscriber;
use App\Models\SubscriberEvent;
use Illuminate\Support\Carbon;

/**
 * What happened between a person and the newsletter, newest first: when they arrived, what they
 * agreed to, what they received, opened and clicked, what bounced, when they left and why.
 */
class SubscriberTimeline
{
    /**
     * @return list<array{type: string, at: string, subject: ?string, message_id: ?string, detail: ?string, machine: bool}>
     */
    public function for(Subscriber $subscriber, int $limit = 150): array
    {
        $events = [];

        $add = function (string $type, ?Carbon $at, ?string $subject = null, ?string $messageId = null, ?string $detail = null, bool $machine = false) use (&$events): void {
            if ($at !== null) {
                $events[] = ['type' => $type, 'at' => $at->toIso8601String(), 'subject' => $subject, 'message_id' => $messageId, 'detail' => $detail, 'machine' => $machine, 'order' => $at->getTimestampMs()];
            }
        };

        $add('added', $subscriber->created_at);
        $add('unsubscribed', $subscriber->unsubscribed_at, $subscriber->unsubscribedFromMessage?->subject, $subscriber->unsubscribed_from_message_id, $subscriber->unsubscribe_reason);

        if ($subscriber->isPaused()) {
            $add('paused', $subscriber->updated_at, detail: $subscriber->paused_until->toIso8601String());
        }

        $subscriber->consents()->latest('id')->limit($limit)->get()->each(function (Consent $consent) use ($add): void {
            $add('consent_requested', $consent->requested_at, detail: $consent->source);
            $add('consent_granted', $consent->granted_at, detail: $consent->source);
            $add('consent_withdrawn', $consent->revoked_at, detail: $consent->revoked_source);
        });

        $sends = $subscriber->messageSends()->with('message:id,subject')->latest()->limit($limit)->get()->keyBy('id');

        SubscriberEvent::query()->where('subscriber_id', $subscriber->id)->latest('id')->limit($limit)->get()
            ->each(fn (SubscriberEvent $event) => $add('event', $event->created_at, $event->name, detail: $event->source));

        $sends->each(function (MessageSend $send) use ($add): void {
            $add('sent', $send->sent_at, $send->message?->subject, $send->message_id);
            $add('delivered', $send->delivered_at, $send->message?->subject, $send->message_id);
            $add('failed', $send->sent_at === null ? $send->failed_at : null, $send->message?->subject, $send->message_id, $send->error_message);
            $add('complained', $send->complained_at, $send->message?->subject, $send->message_id);
        });

        $subjectOf = fn (string $sendId): array => [$sends->get($sendId)?->message?->subject, $sends->get($sendId)?->message_id];

        MessageOpen::query()->whereIn('message_send_id', $sends->keys())->get()->each(function (MessageOpen $open) use ($add, $subjectOf): void {
            $add('opened', $open->opened_at, ...$subjectOf($open->message_send_id), detail: $open->client, machine: $open->is_machine);
        });

        MessageClick::query()->whereIn('message_send_id', $sends->keys())->get()->each(function (MessageClick $click) use ($add, $subjectOf): void {
            $add('clicked', $click->clicked_at, ...$subjectOf($click->message_send_id), detail: $click->url, machine: $click->is_machine);
        });

        Bounce::query()->whereIn('message_send_id', $sends->keys())->get()->each(function (Bounce $bounce) use ($add, $subjectOf): void {
            $add('bounced', $bounce->detected_at, ...$subjectOf((string) $bounce->message_send_id), detail: $bounce->type);
        });

        usort($events, fn (array $a, array $b): int => $b['order'] <=> $a['order']);

        return array_map(fn (array $event): array => array_diff_key($event, ['order' => true]), array_slice($events, 0, $limit));
    }
}
