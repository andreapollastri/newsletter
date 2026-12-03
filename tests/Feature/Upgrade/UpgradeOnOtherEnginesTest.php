<?php

namespace Tests\Feature\Upgrade;

use App\Models\Message;
use App\Models\Tag;
use App\Models\User;
use App\Services\NewsletterReportingService;
use App\Support\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The same upgrade on PostgreSQL and on MySQL/MariaDB — the latter with the database server in
 * UTC, in Rome and elsewhere, because a TIMESTAMP column keeps an instant computed from the zone of
 * the session that wrote it, and 2.x never set one.
 *
 * Needs real servers: runs when UPGRADE_TEST_PGSQL_URL / UPGRADE_TEST_MYSQL_URL are set (CI sets
 * them), is skipped otherwise. The MySQL account must be allowed to SET GLOBAL time_zone and the
 * server must have its time zone tables loaded.
 */
class UpgradeOnOtherEnginesTest extends UpgradeTestCase
{
    private ?string $restoreGlobalZone = null;

    /**
     * @return array<string, array{0: string, 1: ?string, 2: string}>
     */
    public static function engines(): array
    {
        return [
            'PostgreSQL' => ['pgsql', null, 'shift'],
            'MySQL, server in UTC' => ['mysql', '+00:00', 'shift'],
            'MySQL, server in Europe/Rome' => ['mysql', 'Europe/Rome', 'aligned'],
            'MySQL, server in Europe/Berlin (same clock as Rome)' => ['mysql', 'Europe/Berlin', 'aligned'],
            'MySQL, server in America/New_York' => ['mysql', 'America/New_York', 'shift'],
            'MySQL, server at +05:30' => ['mysql', '+05:30', 'shift'],
        ];
    }

    protected function tearDown(): void
    {
        if ($this->restoreGlobalZone !== null) {
            DB::statement('SET GLOBAL time_zone = ?', [$this->restoreGlobalZone]);
        }

        parent::tearDown();

        DB::purge('upgrade');
    }

    #[DataProvider('engines')]
    public function test_the_upgrade_keeps_every_moment(string $engine, ?string $serverZone, string $expectedMode): void
    {
        $this->connectTo($engine, $serverZone);

        $this->installVersion2();
        $this->upgrade();

        $this->assertRowCountsAreUnchanged();
        $this->assertEveryInstantIsUnchanged();
        $this->assertSame($expectedMode, Settings::get('upgrade.timezone')['mode']);

        // A schedule set in 2.x for 09:00 in Rome still fires at 07:00 UTC.
        $scheduled = Message::query()->where('subject', 'Scheduled for next June')->firstOrFail();
        $this->assertTrue($scheduled->scheduled_at->equalTo(Carbon::parse('2027-06-15 07:00:00', 'UTC')));

        // Days are counted in the organisation's zone with this engine's own date functions.
        $service = app(NewsletterReportingService::class);
        foreach (['year-admin', 'spring-day-admin', 'autumn-admin'] as $name) {
            $report = $this->fixture['reports'][$name];
            $result = $service->build(User::query()->where('email', $report['user'])->firstOrFail(), null, Carbon::parse($report['from']), Carbon::parse($report['to']));

            $this->assertSame($report['result']['summary'], $result['summary'], $name);
            $this->assertSame($report['result']['timeseries'], $result['timeseries'], $name);
        }

        $this->post('/login', ['email' => 'elena@example.test', 'password' => $this->fixture['credentials']['password']])->assertRedirect('/');

        // What 3.0 writes from now on is UTC, whatever the server's zone.
        $this->travelTo(Carbon::parse('2026-12-01 08:15:00', 'UTC'));
        $tag = Tag::query()->create(['name' => 'written-by-version-3']);
        $this->assertSame('2026-12-01 08:15:00', (string) DB::table('tags')->where('id', $tag->id)->value('created_at'));
        $this->assertSame(1, DB::table('tags')->where('created_at', '>=', Carbon::parse('2026-12-01 09:15:00', 'Europe/Rome')->utc())->count());
        $this->assertTrue($tag->fresh()->created_at->equalTo(Carbon::parse('2026-12-01 08:15:00', 'UTC')));

        $this->assertStringContainsString('Nothing to migrate', $this->upgrade());
        $this->assertEveryInstantIsUnchanged();
    }

    private function connectTo(string $engine, ?string $serverZone): void
    {
        $url = env($engine === 'pgsql' ? 'UPGRADE_TEST_PGSQL_URL' : 'UPGRADE_TEST_MYSQL_URL');

        if (! is_string($url) || $url === '') {
            $this->markTestSkipped("No {$engine} server configured for the upgrade tests.");
        }

        $driver = $engine === 'pgsql' ? 'pgsql' : (str_starts_with($url, 'mariadb') ? 'mariadb' : 'mysql');

        config([
            'database.connections.upgrade' => array_merge(config("database.connections.{$driver}"), ['url' => $url]),
            'database.default' => 'upgrade',
        ]);
        DB::purge('upgrade');

        if ($serverZone !== null) {
            $this->restoreGlobalZone = (string) DB::selectOne('SELECT @@GLOBAL.time_zone AS zone')->zone;
            DB::statement('SET GLOBAL time_zone = ?', [$serverZone]);
            // New sessions take the server's zone, as the connections of 2.x did.
            DB::purge('upgrade');
        }
    }
}
