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

            $activity->ip_address ??= self::address($request?->ip());
            $activity->user_agent ??= $request === null ? null : mb_substr((string) $request->userAgent(), 0, 512);
            $activity->causer_label ??= self::labelFor($activity->causer);
            $activity->subject_label ??= self::labelFor($activity->subject);

            return null;
        });
    }

    /**
     * The address as it is kept: whole, or shortened when `AUDIT_MASK_IP` is on.
     */
    public static function address(?string $ip): ?string
    {
        if ($ip === null || $ip === '' || ! config('activitylog.mask_ip')) {
            return $ip;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return preg_replace('/\.\d+$/', '.0', $ip);
        }

        $packed = @inet_pton($ip);

        // An IPv6 address keeps its first 48 bits: the network, not the device.
        return $packed === false ? null : (inet_ntop(substr($packed, 0, 6).str_repeat("\0", 10)) ?: null);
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
