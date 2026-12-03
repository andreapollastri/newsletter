<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\SystemNotification;
use App\Support\Permissions;
use App\Support\SendingQueue;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Dispatched on the default queue of an installation that still sends on the legacy one.
 * The first time a worker runs it, a worker is known to consume the default queue: sending moves there.
 *
 * Unique for a week, so at most one probe waits when no worker listens yet.
 */
class ProbeDefaultQueue implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 604800;

    public function handle(): void
    {
        if (! SendingQueue::isLegacy()) {
            return;
        }

        $previous = SendingQueue::name();

        Settings::forget(SendingQueue::SETTING);
        Settings::set('sending.queue_switched_at', now()->toIso8601String());

        User::role(Permissions::ADMINISTRATOR)->whereNull('suspended_at')->each(function (User $user) use ($previous): void {
            $locale = $user->preferredLocale();

            $user->notify(new SystemNotification(
                __('Sending moved to the default queue', [], $locale),
                __('A worker is consuming the default queue: newsletters no longer use the ":queue" queue.', ['queue' => $previous], $locale),
                'success',
            ));
        });
    }
}
