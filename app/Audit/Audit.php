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
     * After an account is deleted, its entries keep what happened but no longer say who it was: the
     * name and email become a pseudonym (the same in every language), and the address and browser are
     * removed (GDPR, art. 17).
     * Returns the pseudonym.
     */
    public static function forget(Model $person): string
    {
        $id = (string) $person->getKey();
        $alias = 'Deleted account #'.substr(hash_hmac('sha256', $person::class.'|'.$id, (string) config('app.key')), 0, 10);
        $email = $person->getAttribute('email');
        $blank = ['ip_address' => null, 'user_agent' => null];

        Activity::query()->where('causer_type', $person::class)->where('causer_id', $id)->update(['causer_label' => $alias] + $blank);
        Activity::query()->where('subject_type', $person::class)->where('subject_id', $id)->update(['subject_label' => $alias, 'properties' => null, 'attribute_changes' => null] + $blank);

        if (is_string($email) && $email !== '') {
            // Failed attempts name the address that was typed, even when it matched no account at the time.
            Activity::query()->whereNull('subject_id')->where('subject_label', $email)->update(['subject_label' => $alias, 'properties' => null] + $blank);
        }

        return $alias;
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
