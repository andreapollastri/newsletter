<?php

use App\Models\User;
use App\Notifications\SystemNotification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One notice for the Administrators of an installation that came from 2.x: what the automatic
 * upgrade changed and what to review. The details are read from `settings` when the page opens.
 */
return new class extends Migration
{
    public function up(): void
    {
        $origin = DB::table('settings')->where('key', 'installation.origin')->value('value');
        if ($origin === null || json_decode((string) $origin, true) !== '2.x') {
            return;
        }

        $administrators = DB::table('users')->where('role', 'administrator')->pluck('id');
        $now = now();

        foreach ($administrators as $id) {
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => SystemNotification::class,
                'notifiable_type' => User::class,
                'notifiable_id' => $id,
                'data' => json_encode([
                    'title' => 'Newsletter was upgraded to version 3',
                    'body' => 'See what the upgrade changed and what to review.',
                    'status' => 'info',
                    'url' => '/settings/upgrade',
                    'translate' => true,
                ]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('notifications')->where('type', SystemNotification::class)->where('data', 'like', '%/settings/upgrade%')->delete();
    }
};
