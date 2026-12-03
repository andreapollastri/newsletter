<?php

namespace App\Support;

/**
 * The queue newsletters are sent on.
 *
 * 3.0 uses Laravel's default queue. An installation that comes from 2.x starts on the dedicated
 * `newsletters` queue its workers were listening on, and moves to the default one by itself as soon
 * as a worker is seen consuming it (see ProbeDefaultQueue).
 */
final class SendingQueue
{
    public const string LEGACY = 'newsletters';

    public const string SETTING = 'sending.queue';

    /**
     * @return string|null the queue name, or null for the default queue of the connection
     */
    public static function name(): ?string
    {
        $queue = Settings::get(self::SETTING);

        return is_string($queue) && $queue !== '' ? $queue : null;
    }

    public static function isLegacy(): bool
    {
        return self::name() !== null;
    }
}
