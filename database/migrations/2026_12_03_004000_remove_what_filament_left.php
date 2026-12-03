<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Removes what the Filament panel of 2.x left in the database and on disk, now that nothing reads it:
 *
 * - `imports`, `exports`, `failed_import_rows`: the history of its import and export actions (the
 *   last one holds rows of subscriber files that failed to import);
 * - the files of those exports, and Livewire's temporary uploads;
 * - its second-factor columns on `users` (the authenticator secrets were moved to Fortify's columns
 *   by an earlier migration; email codes have no equivalent);
 * - the shape of its notifications, rewritten as ordinary Laravel notifications.
 *
 * None of this can be brought back: `down()` does nothing.
 */
return new class extends Migration
{
    private const string FILAMENT_NOTIFICATION = 'Filament\\Notifications\\DatabaseNotification';

    private const string SYSTEM_NOTIFICATION = 'App\\Notifications\\SystemNotification';

    public function up(): void
    {
        foreach (['failed_import_rows', 'imports', 'exports'] as $table) {
            Schema::dropIfExists($table);
        }

        $columns = array_values(array_filter(
            ['app_authentication_secret', 'app_authentication_recovery_codes', 'has_email_authentication'],
            fn (string $column): bool => Schema::hasColumn('users', $column),
        ));

        if ($columns !== []) {
            Schema::table('users', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }

        $this->rewriteNotifications();
        $this->deleteFiles();
    }

    public function down(): void
    {
        //
    }

    /**
     * Keeps what people read (title, text, tone, the link of the first button) and drops the rest.
     */
    private function rewriteNotifications(): void
    {
        if (! Schema::hasTable('notifications')) {
            return;
        }

        DB::table('notifications')->where('type', self::FILAMENT_NOTIFICATION)->orderBy('id')->chunkById(200, function ($notifications): void {
            foreach ($notifications as $notification) {
                $data = json_decode((string) $notification->data, true);
                $data = is_array($data) ? $data : [];
                $url = $data['actions'][0]['url'] ?? null;

                DB::table('notifications')->where('id', $notification->id)->update([
                    'type' => self::SYSTEM_NOTIFICATION,
                    'data' => json_encode([
                        'title' => (string) ($data['title'] ?? ''),
                        'body' => isset($data['body']) ? (string) $data['body'] : null,
                        'status' => in_array($data['status'] ?? null, ['success', 'warning', 'danger', 'info'], true) ? $data['status'] : 'info',
                        'url' => is_string($url) && $url !== '' ? $url : null,
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            }
        });
    }

    /**
     * Exported subscriber lists must not outlive the panel that made them. A disk that cannot be
     * reached does not stop the upgrade.
     */
    private function deleteFiles(): void
    {
        foreach (array_unique(['local', 'public', (string) config('filesystems.default')]) as $disk) {
            if (config("filesystems.disks.{$disk}") === null) {
                continue;
            }

            foreach (['filament_exports', 'livewire-tmp'] as $directory) {
                try {
                    Storage::disk($disk)->deleteDirectory($directory);
                } catch (Throwable) {
                    // Left where it is: `php artisan newsletter:upgrade --check` reports it.
                }
            }
        }
    }
};
