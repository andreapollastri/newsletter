<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * First migration of 3.0: a preflight that fails before anything is changed, then the `settings`
 * table every later migration relies on.
 *
 * The 2.3 self-updater runs `migrate` on its own: when this throws, it restores code and database
 * and shows the message on its Updates page.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb', 'pgsql'], true)) {
            throw new RuntimeException("Newsletter 3 supports SQLite, MySQL, MariaDB and PostgreSQL; this database is \"{$driver}\". Nothing was changed.");
        }

        $upgrading = Schema::hasTable('users') && DB::table('users')->exists();

        if ($upgrading && $driver === 'sqlite') {
            $this->assertRoomToRewrite((string) DB::getDatabaseName());
        }

        if (! Schema::hasTable('settings')) {
            Schema::create('settings', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->json('value')->nullable();
                $table->timestamps();
            });
        }

        if (DB::table('settings')->where('key', 'installation.origin')->exists()) {
            return;
        }

        $now = now();
        $seed = [
            'installation.origin' => $upgrading ? '2.x' : '3.x',
            'installation.version_3_at' => $now->toIso8601String(),
            'organisation.name' => (string) config('app.name'),
            // 2.x showed every time in Rome: an upgraded installation keeps reading the same clock.
            'organisation.timezone' => $upgrading ? 'Europe/Rome' : 'UTC',
        ];

        if ($upgrading) {
            // Workers of a 2.x installation listen on this queue; sending stays there until a worker
            // is seen on the default one.
            $seed['sending.queue'] = 'newsletters';
        }

        foreach ($seed as $key => $value) {
            DB::table('settings')->insert(['key' => $key, 'value' => json_encode($value), 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }

    /**
     * Converting the stored times rewrites most rows: SQLite needs room for its journal.
     */
    private function assertRoomToRewrite(string $database): void
    {
        if ($database === ':memory:' || ! is_file($database)) {
            return;
        }

        $needed = (int) filesize($database) * 2;
        $free = @disk_free_space(dirname($database));

        if ($free !== false && $free < $needed) {
            throw new RuntimeException(sprintf(
                'Not enough free disk space to upgrade the database: %d MB needed, %d MB available. Nothing was changed.',
                (int) ceil($needed / 1048576),
                (int) floor($free / 1048576),
            ));
        }
    }
};
