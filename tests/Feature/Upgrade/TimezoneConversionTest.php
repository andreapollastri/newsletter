<?php

namespace Tests\Feature\Upgrade;

use App\Support\Settings;
use App\Support\Upgrade\TimezoneConversion;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The one in-place rewrite of the upgrade: Rome wall-clock times become UTC.
 */
class TimezoneConversionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('legacy_events', function (Blueprint $table) {
            $table->id();
            $table->string('label');
            $table->timestamp('happened_at')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->date('day')->nullable();
            $table->unsignedInteger('unix')->nullable();
        });
    }

    private function conversion(): TimezoneConversion
    {
        return new TimezoneConversion(DB::connection());
    }

    public function test_the_periods_of_rome_are_cut_where_a_clock_in_rome_shows_three(): void
    {
        $boundaries = TimezoneConversion::boundaries('Europe/Rome', '2026-01-01 00:00:00', '2026-12-31 23:59:59');

        $this->assertSame(3600, $boundaries['first']);
        $this->assertSame([
            // Spring: 02:00–02:59 never existed; anything before 03:00 is still winter time.
            ['before' => '2026-03-29 03:00:00', 'offset' => 7200],
            // Autumn: 02:00–02:59 happened twice; anything before 03:00 is read as summer time.
            ['before' => '2026-10-25 03:00:00', 'offset' => 3600],
        ], $boundaries['changes']);
    }

    public function test_a_zone_without_daylight_saving_has_one_period(): void
    {
        $this->assertSame(['first' => 0, 'changes' => []], TimezoneConversion::boundaries('UTC', '2020-01-01 00:00:00', '2030-01-01 00:00:00'));
    }

    public function test_only_date_time_columns_are_converted(): void
    {
        DB::table('legacy_events')->insert([
            ['label' => 'winter', 'happened_at' => '2026-01-15 12:00:00', 'scheduled_at' => null, 'created_at' => '2026-01-15 00:30:00', 'day' => '2026-01-15', 'unix' => 1768478400],
            ['label' => 'summer', 'happened_at' => '2026-07-15 12:00:00', 'scheduled_at' => '2027-07-01 08:00:00', 'created_at' => '2026-07-15 01:00:00', 'day' => '2026-07-15', 'unix' => 1784116800],
            ['label' => 'never-existed', 'happened_at' => '2026-03-29 02:30:00', 'scheduled_at' => null, 'created_at' => null, 'day' => null, 'unix' => null],
        ]);

        $targets = $this->conversion()->targets();
        $this->assertSame(['happened_at', 'scheduled_at', 'created_at'], array_keys($targets['legacy_events']));
        $this->assertArrayNotHasKey('settings', $targets);
        $this->assertArrayNotHasKey('migrations', $targets);
        $this->assertArrayNotHasKey('jobs', $targets, 'queue tables keep Unix time, which is already absolute');

        $summary = $this->conversion()->run();

        $rows = DB::table('legacy_events')->orderBy('id')->get()->keyBy('label');
        $this->assertSame('2026-01-15 11:00:00', $rows['winter']->happened_at);
        // Half past midnight on the 15th in Rome is still the 14th in UTC.
        $this->assertSame('2026-01-14 23:30:00', $rows['winter']->created_at);
        $this->assertSame('2026-01-15', $rows['winter']->day);
        $this->assertSame(1768478400, (int) $rows['winter']->unix);
        $this->assertSame('2026-07-15 10:00:00', $rows['summer']->happened_at);
        $this->assertSame('2027-07-01 06:00:00', $rows['summer']->scheduled_at);
        $this->assertSame('2026-07-14 23:00:00', $rows['summer']->created_at);
        $this->assertSame('2026-03-29 01:30:00', $rows['never-existed']->happened_at);
        $this->assertNull($rows['never-existed']->created_at);
        $this->assertSame(3, $summary['tables']['legacy_events']);
    }

    public function test_a_value_that_is_not_a_date_is_left_as_it_is(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Only SQLite can hold text in a date-time column.');
        }

        DB::table('legacy_events')->insert(['label' => 'odd', 'happened_at' => 'not a date', 'created_at' => '2026-07-15 12:00:00']);

        $this->conversion()->run();

        $row = DB::table('legacy_events')->first();
        $this->assertSame('not a date', $row->happened_at);
        $this->assertSame('2026-07-15 10:00:00', $row->created_at);
    }

    public function test_a_table_is_never_converted_twice(): void
    {
        DB::table('legacy_events')->insert(['label' => 'once', 'happened_at' => '2026-07-15 12:00:00']);

        $this->conversion()->run();
        $again = $this->conversion()->run();

        $this->assertSame([], $again['tables']);
        $this->assertSame('2026-07-15 10:00:00', DB::table('legacy_events')->value('happened_at'));
    }

    public function test_an_interrupted_run_resumes_with_the_tables_that_are_left(): void
    {
        DB::table('legacy_events')->insert(['label' => 'done-before', 'happened_at' => '2026-07-15 10:00:00']);
        DB::table('users')->insert(['name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'x', 'created_at' => '2026-07-15 12:00:00']);

        // A first run converted `legacy_events`, recorded it, then died before reaching `users`.
        Settings::set(TimezoneConversion::PROGRESS_KEY, ['legacy_events']);

        $summary = $this->conversion()->run();

        $this->assertArrayNotHasKey('legacy_events', $summary['tables']);
        $this->assertSame('2026-07-15 10:00:00', DB::table('legacy_events')->value('happened_at'));
        $this->assertSame('2026-07-15 10:00:00', DB::table('users')->value('created_at'));
    }

    public function test_the_sweep_moves_late_writes_of_a_version_2_worker_and_nothing_else(): void
    {
        $this->travelTo('2026-07-15 10:00:00');
        // The upgrade converted this table (the ones 3.0 created later are never swept).
        Settings::set(TimezoneConversion::PROGRESS_KEY, ['legacy_events']);

        DB::table('legacy_events')->insert([
            // Written after the conversion by a worker that still ran 2.x: Rome time in a UTC column.
            ['label' => 'late-worker', 'happened_at' => null, 'scheduled_at' => null, 'created_at' => '2026-07-15 12:00:05'],
            ['label' => 'normal', 'happened_at' => null, 'scheduled_at' => null, 'created_at' => '2026-07-15 09:59:00'],
            // A schedule is allowed to be in the future.
            ['label' => 'scheduled', 'happened_at' => null, 'scheduled_at' => '2026-07-20 09:00:00', 'created_at' => '2026-07-15 09:00:00'],
        ]);

        $this->assertSame(1, $this->conversion()->sweepFutureEvents());

        $rows = DB::table('legacy_events')->get()->keyBy('label');
        $this->assertSame('2026-07-15 10:00:05', $rows['late-worker']->created_at);
        $this->assertSame('2026-07-15 09:59:00', $rows['normal']->created_at);
        $this->assertSame('2026-07-20 09:00:00', $rows['scheduled']->scheduled_at);
        $this->assertSame(0, $this->conversion()->sweepFutureEvents());
    }

    public function test_the_sweep_command_runs_for_a_day_after_the_upgrade(): void
    {
        $this->travelTo('2026-07-15 10:00:00');
        // The upgrade converted this table (the ones 3.0 created later are never swept).
        Settings::set(TimezoneConversion::PROGRESS_KEY, ['legacy_events']);
        DB::table('legacy_events')->insert(['label' => 'late', 'created_at' => '2026-07-15 12:00:05']);

        // Not an upgraded installation: nothing to do.
        $this->artisan('newsletter:upgrade', ['--sweep' => true])->assertSuccessful();
        $this->assertSame('2026-07-15 12:00:05', DB::table('legacy_events')->value('created_at'));

        Settings::set('upgrade.timezone.sweep_until', now()->addDay()->toIso8601String());
        $this->artisan('newsletter:upgrade', ['--sweep' => true])->assertSuccessful();
        $this->assertSame('2026-07-15 10:00:05', DB::table('legacy_events')->value('created_at'));
        $this->assertSame(1, Settings::get('upgrade.timezone.swept'));

        $this->travel(2)->days();
        $this->artisan('newsletter:upgrade', ['--sweep' => true])->assertSuccessful();
        $this->assertNull(Settings::get('upgrade.timezone.sweep_until'));
    }

    public function test_the_check_reports_what_will_be_touched_without_changing_anything(): void
    {
        DB::table('legacy_events')->insert(['label' => 'kept', 'happened_at' => '2026-07-15 12:00:00']);

        $this->artisan('newsletter:upgrade', ['--check' => true])
            ->expectsOutputToContain('legacy_events')
            ->assertSuccessful();

        $this->assertSame('2026-07-15 12:00:00', DB::table('legacy_events')->value('happened_at'));
    }
}
