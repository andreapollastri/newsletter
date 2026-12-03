<?php

namespace App\Audit;

use App\Models\Activity;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes entries of the audit log that are not plain model changes: access events and actions.
 */
final class Audit
{
    public const string ACCESS = 'access';

    public const string ACTIONS = 'actions';

    /**
     * @param  array<string, mixed>  $properties
     */
    public static function access(string $event, ?Model $user = null, array $properties = []): void
    {
        self::write(self::ACCESS, $event, $user, $user, $properties);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    public static function action(string $event, ?Model $subject = null, array $properties = [], ?Model $causer = null): void
    {
        self::write(self::ACTIONS, $event, $subject, $causer ?? auth()->user(), $properties);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private static function write(string $log, string $event, ?Model $subject, ?Model $causer, array $properties): void
    {
        $logger = activity($log)->event($event)->withProperties($properties);

        if ($subject !== null) {
            $logger->performedOn($subject);
        }

        if ($causer !== null) {
            $logger->causedBy($causer);
        } else {
            $logger->causedByAnonymous();
        }

        if (isset($properties['email']) && $subject === null) {
            $logger->tap(fn (Activity $activity) => $activity->subject_label = (string) $properties['email']);
        }

        $logger->log($event);
    }
}
