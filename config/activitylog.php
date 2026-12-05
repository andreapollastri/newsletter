<?php

use App\Models\Activity;
use Spatie\Activitylog\Actions\CleanActivityLogAction;
use Spatie\Activitylog\Actions\LogActivityAction;

return [

    /*
     * The audit log is always on: it is how administrators see who did what.
     */
    'enabled' => env('ACTIVITYLOG_ENABLED', true),

    /*
     * Entries older than this are pruned by the scheduler (`activitylog:clean`).
     * Settings → Privacy can shorten or lengthen it (`audit.retention_days`).
     */
    'clean_after_days' => max(1, (int) env('AUDIT_RETENTION_DAYS', 365)),

    /*
     * With AUDIT_MASK_IP on, addresses are kept shortened (IPv4 /24, IPv6 /48): the network, not the device.
     */
    'mask_ip' => (bool) env('AUDIT_MASK_IP', false),

    'default_log_name' => 'actions',

    'default_auth_driver' => null,

    'include_soft_deleted_subjects' => true,

    'activity_model' => Activity::class,

    /*
     * Never written to the log, whatever a model declares.
     */
    'default_except_attributes' => [
        'password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'invitation_token',
        'html_content', 'updated_at', 'created_at',
    ],

    'buffer' => [
        'enabled' => env('ACTIVITYLOG_BUFFER_ENABLED', false),
    ],

    'actions' => [
        'log_activity' => LogActivityAction::class,
        'clean_log' => CleanActivityLogAction::class,
    ],

];
