<?php

namespace Tests\Feature\Upgrade;

use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Builds a database exactly as Newsletter 2.3.1 left it, then lets a test upgrade it.
 *
 * The rows come from `tests/Fixtures/upgrade-2.3.1.json`, written once by a real 2.3.1 application
 * (APP_TIMEZONE Europe/Rome): users with the second factors of 2.x, messages, sends, tokens, a queued
 * job, a notification — with times on both sides of both daylight-saving changes of 2026.
 */
abstract class UpgradeTestCase extends TestCase
{
    /** Parents before children. */
    private const array INSERT_ORDER = [
        'users', 'tags', 'templates', 'campaigns', 'messages', 'subscribers', 'subscriber_tag', 'message_tag',
        'message_excluded_tag', 'message_sends', 'message_opens', 'message_clicks', 'bounces',
        'personal_access_tokens', 'notifications', 'jobs', 'password_reset_tokens', 'failed_jobs',
    ];

    /** @var array<string, mixed> */
    protected array $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/upgrade-2.3.1.json')), true, flags: JSON_THROW_ON_ERROR);

        // The fixture was encrypted and rendered by an installation with this key and this address.
        config(['app.key' => $this->fixture['app_key'], 'app.url' => 'https://newsletter.example.test']);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }

    protected function tearDown(): void
    {
        // These tests build their own database: leave nothing behind for the tests that follow
        // (on a real server the next test that refreshes the database migrates it again).
        Artisan::call('db:wipe', ['--force' => true]);
        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }

    /**
     * The schema of 2.3.1 (its own migrations, nothing newer) filled with the rows of the fixture.
     */
    protected function installVersion2(): void
    {
        Artisan::call('db:wipe', ['--force' => true]);

        $directory = storage_path('framework/testing/migrations-2.3.1-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($directory);
        foreach ($this->fixture['migrations'] as $migration) {
            File::copy(database_path("migrations/{$migration}.php"), "{$directory}/{$migration}.php");
        }

        $migrator = app('migrator');
        if (! $migrator->repositoryExists()) {
            $migrator->getRepository()->createRepository();
        }
        $migrator->run([$directory]);
        File::deleteDirectory($directory);

        $this->asVersion2Wrote(function (): void {
            $tables = array_unique([...self::INSERT_ORDER, ...array_keys($this->fixture['tables'])]);

            foreach ($tables as $table) {
                $rows = $this->fixture['tables'][$table] ?? [];
                if ($rows === []) {
                    continue;
                }

                $booleans = collect(Schema::getColumns($table))->filter(fn (array $column): bool => in_array($column['type_name'], ['bool', 'boolean', 'tinyint'], true))->pluck('name')->all();

                foreach ($rows as $row) {
                    foreach ($booleans as $column) {
                        if (array_key_exists($column, $row) && $row[$column] !== null) {
                            $row[$column] = (bool) $row[$column];
                        }
                    }
                    DB::table($table)->insert($row);
                }
            }
        });

        if (DB::getDriverName() === 'pgsql') {
            foreach (['users', 'personal_access_tokens', 'jobs', 'failed_jobs'] as $table) {
                DB::statement("SELECT setval(pg_get_serial_sequence('{$table}', 'id'), (SELECT COALESCE(MAX(id), 1) FROM {$table}))");
            }
        }
    }

    /**
     * What the 2.3 self-updater runs: `php artisan migrate --force`, nothing else.
     */
    protected function upgrade(): string
    {
        Artisan::call('migrate', ['--force' => true]);

        Settings::flush();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return Artisan::output();
    }

    /**
     * 2.x never set a session time zone on MySQL: its writes were read in the server's zone.
     */
    protected function asVersion2Wrote(callable $callback): void
    {
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);

        if ($mysql) {
            DB::statement('SET SESSION time_zone = @@GLOBAL.time_zone');
        }

        try {
            $callback();
        } finally {
            if ($mysql) {
                DB::statement("SET SESSION time_zone = '+00:00'");
            }
        }
    }

    /**
     * The instant a wall-clock time of the fixture stands for.
     */
    protected function utc(string $wallClock): string
    {
        return $this->fixture['wall_clock_to_utc'][$wallClock]
            ?? Carbon::parse($wallClock, 'Europe/Rome')->utc()->format('Y-m-d H:i:s');
    }

    /**
     * Every date-time of every row of the fixture now holds the same moment, in UTC.
     */
    protected function assertEveryInstantIsUnchanged(): void
    {
        $checked = 0;

        foreach ($this->fixture['tables'] as $table => $rows) {
            $key = array_key_exists('id', $rows[0]) ? ['id'] : array_values(array_filter(array_keys($rows[0]), fn (string $column): bool => str_ends_with($column, '_id') || in_array($column, ['email', 'uuid'], true)));

            foreach ($rows as $row) {
                $current = (array) DB::table($table)->where(array_intersect_key($row, array_flip($key)))->first();
                $this->assertNotSame([], $current, "{$table} lost a row");

                foreach ($row as $column => $value) {
                    if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) !== 1) {
                        continue;
                    }
                    $this->assertSame($this->utc($value), substr((string) $current[$column], 0, 19), "{$table}.{$column} was {$value} in Rome");
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(100, $checked);
    }

    protected function assertRowCountsAreUnchanged(): void
    {
        foreach ($this->fixture['tables'] as $table => $rows) {
            $expected = count($rows);
            // Each Administrator (two in the fixture) is told about the upgrade, and that public
            // sign-up — kept on, since there are subscribers — can now be switched off.
            if ($table === 'notifications') {
                $expected += 4;
            }
            $this->assertSame($expected, DB::table($table)->count(), $table);
        }
    }
}
