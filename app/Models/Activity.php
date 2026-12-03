<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Activity as SpatieActivity;

/**
 * One entry of the audit log. Besides what the package stores it keeps where the action came from
 * and readable labels, so an entry still makes sense after its actor or subject is deleted.
 *
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property string|null $causer_label
 * @property string|null $subject_label
 */
class Activity extends SpatieActivity
{
    /** Logs written by a model that changes: kept only when a person (or a token) made the change. */
    public const array MODEL_LOGS = ['users', 'subscribers', 'tags', 'templates', 'campaigns', 'messages', 'roles', 'sso'];

    protected static function booted(): void
    {
        static::creating(function (Activity $activity): ?bool {
            if ($activity->causer_id === null && in_array($activity->log_name, self::MODEL_LOGS, true)) {
                // Changes made by the system itself (queue workers, public pages) are not audit events.
                return false;
            }

            $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

            $activity->ip_address ??= $request?->ip();
            $activity->user_agent ??= $request === null ? null : mb_substr((string) $request->userAgent(), 0, 512);
            $activity->causer_label ??= self::labelFor($activity->causer);
            $activity->subject_label ??= self::labelFor($activity->subject);

            return null;
        });
    }

    public static function labelFor(?Model $model): ?string
    {
        if ($model === null) {
            return null;
        }

        foreach (['email', 'name', 'subject', 'title'] as $attribute) {
            $value = $model->getAttribute($attribute);
            if (is_string($value) && $value !== '') {
                return mb_substr($value, 0, 255);
            }
        }

        return (string) $model->getKey();
    }
}
