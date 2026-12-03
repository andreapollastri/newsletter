<?php

use App\Models\User;
use App\Notifications\SystemNotification;
use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Public sign-up (the page and the form embedded in other sites) can be switched off, and is off on
 * a new installation. One that already has subscribers keeps it on — an update must not take a
 * working sign-up form down — and its Administrators are told where the switch is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('settings')->where('key', 'subscribe.public')->exists() || ! DB::table('subscribers')->exists()) {
            return;
        }

        $now = now();
        DB::table('settings')->insert(['key' => 'subscribe.public', 'value' => json_encode(true), 'created_at' => $now, 'updated_at' => $now]);

        $administrators = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', Permissions::ADMINISTRATOR)
            ->where('model_has_roles.model_type', User::class)
            ->pluck('model_has_roles.model_id');

        foreach ($administrators as $id) {
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => SystemNotification::class,
                'notifiable_type' => User::class,
                'notifiable_id' => $id,
                'data' => json_encode([
                    'title' => 'Public sign-up can now be switched off',
                    'body' => 'It stays on here because this installation already has subscribers. If you do not use the sign-up page, switch it off in Settings.',
                    'status' => 'info',
                    'url' => '/settings',
                    'translate' => true,
                ]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'subscribe.public')->delete();
    }
};
