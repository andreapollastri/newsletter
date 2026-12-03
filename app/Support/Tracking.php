<?php

namespace App\Support;

use App\Models\Subscriber;

/**
 * How much the installation records about opens and clicks (Settings → Privacy).
 *
 * - `full`: who opened and clicked, when, from which address and with which program.
 * - `anonymous`: that a message was opened or a link clicked — no IP address, no user agent.
 * - `off`: nothing; emails go out without the pixel and with their links untouched.
 */
final class Tracking
{
    public const array MODES = ['full', 'anonymous', 'off'];

    public static function mode(): string
    {
        if (! config('newsletter.tracking.enabled', true)) {
            return 'off';
        }

        $mode = Settings::get('privacy.tracking', 'full');

        return in_array($mode, self::MODES, true) ? $mode : 'full';
    }

    /** Whether emails to this person carry the pixel and the tracked links. */
    public static function appliesTo(?Subscriber $subscriber): bool
    {
        return self::mode() !== 'off' && ! ($subscriber?->do_not_track ?? false);
    }

    /** Whether the address and the program a request comes from may be stored. */
    public static function keepsRequestDetails(): bool
    {
        return self::mode() === 'full';
    }
}
