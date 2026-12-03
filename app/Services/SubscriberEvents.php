<?php

namespace App\Services;

use App\Models\Subscriber;
use App\Models\SubscriberEvent;

/**
 * Events other systems tell us about: "purchase", "trial.started", "booking_cancelled".
 *
 * An event is a name and, optionally, some data, tied to a subscriber. Automations that start with
 * that event pick the person up at their next pass (AutomationRunner). Nothing here creates a
 * subscriber: joining the list goes through consent, events are about people already on it.
 */
class SubscriberEvents
{
    /** What an event may carry, once written as JSON. */
    public const int MAX_PAYLOAD_BYTES = 16_384;

    /**
     * A name as it is stored: lower case, letters, digits, and . _ - : inside. Null when it cannot be one.
     */
    public static function name(mixed $name): ?string
    {
        $name = is_string($name) ? strtolower(trim($name)) : '';

        return preg_match('/^[a-z0-9][a-z0-9._:-]{0,59}$/', $name) === 1 ? $name : null;
    }

    /**
     * Whether the data fits: an object (not a list, not a bare value) of at most MAX_PAYLOAD_BYTES.
     */
    public static function fits(mixed $payload): bool
    {
        return is_array($payload) && ($payload === [] || ! array_is_list($payload)) && strlen((string) json_encode($payload)) <= self::MAX_PAYLOAD_BYTES;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(Subscriber $subscriber, string $name, array $payload, string $source): SubscriberEvent
    {
        return SubscriberEvent::query()->create([
            'subscriber_id' => $subscriber->id,
            'name' => $name,
            'payload' => $payload === [] ? null : $payload,
            'source' => $source,
        ]);
    }
}
