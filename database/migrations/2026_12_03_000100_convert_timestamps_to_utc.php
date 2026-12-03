<?php

use App\Support\Upgrade\TimezoneConversion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2.x stored every date-time as Rome wall-clock time; 3.0 stores UTC.
 *
 * Runs only on installations that come from 2.x. Each table is converted in its own transaction and
 * recorded, so an interrupted run resumes where it stopped and never converts a table twice.
 */
return new class extends Migration
{
    /** Each table has its own transaction; an outer one would defeat resuming. */
    public $withinTransaction = false;

    public function up(): void
    {
        $origin = DB::table('settings')->where('key', 'installation.origin')->value('value');
        if ($origin === null || json_decode((string) $origin, true) !== '2.x') {
            return;
        }

        $summary = (new TimezoneConversion(DB::connection()))->run();

        DB::table('settings')->updateOrInsert(
            ['key' => 'upgrade.timezone'],
            ['value' => json_encode([
                'from' => $summary['zone'],
                'mode' => $summary['mode'],
                'tables' => count($summary['tables']),
                'rows' => array_sum($summary['tables']),
                'skipped' => $summary['skipped'],
                'converted_at' => now()->toIso8601String(),
            ]), 'updated_at' => now()],
        );

        // Catch rows written by a 2.x worker that was still running: see newsletter:upgrade --sweep.
        DB::table('settings')->updateOrInsert(
            ['key' => 'upgrade.timezone.sweep_until'],
            ['value' => json_encode(now()->addDay()->toIso8601String()), 'updated_at' => now()],
        );
    }

    public function down(): void
    {
        // One way: the previous values are in the backup the updater takes before migrating.
    }
};
