<?php

namespace App\Console\Commands\Newsletter;

use App\Support\Settings;
use App\Support\Upgrade\TimezoneConversion;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

class Upgrade extends Command
{
    protected $signature = 'newsletter:upgrade
        {--check : Report what the upgrade from 2.x will touch, without changing anything}
        {--sweep : Correct event times a 2.x worker wrote after the conversion to UTC}';

    protected $description = 'Checks and housekeeping for installations that come from Newsletter 2.x';

    public function handle(): int
    {
        if ($this->option('sweep')) {
            return $this->sweep();
        }

        return $this->check();
    }

    /**
     * Read-only: what `migrate` will do on this database.
     */
    private function check(): int
    {
        $conversion = new TimezoneConversion(DB::connection());

        $this->reportWhatThePanelLeft();

        if (Schema::hasTable('settings') && Settings::get('upgrade.timezone') !== null) {
            $this->components->info('This database already stores UTC (converted on '.Settings::get('upgrade.timezone')['converted_at'].').');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($conversion->targets() as $table => $columns) {
            $rows[] = [$table, implode(', ', array_keys($columns)), DB::table($table)->count()];
        }

        $this->components->info('Date-time columns that will be converted from '.TimezoneConversion::LEGACY_ZONE.' to UTC:');
        $this->table(['Table', 'Columns', 'Rows'], $rows);

        if (Schema::hasColumn('users', 'has_email_authentication')) {
            $emailCodes = DB::table('users')->where('has_email_authentication', true)->whereNull('app_authentication_secret')->pluck('email');
            if ($emailCodes->isNotEmpty()) {
                $this->components->warn('These people use email codes as second factor and will have to set up an authenticator app or a passkey at their next sign-in: '.$emailCodes->implode(', '));
            }
        }

        return self::SUCCESS;
    }

    /**
     * The tables and files of the Filament panel of 2.x: removed by `migrate`, listed here before it
     * runs, and afterwards if a disk could not be cleaned.
     */
    private function reportWhatThePanelLeft(): void
    {
        $tables = array_values(array_filter(['imports', 'exports', 'failed_import_rows'], Schema::hasTable(...)));

        if ($tables !== []) {
            $this->components->info('Tables of the old panel that will be removed for good:');
            $this->table(['Table', 'Rows'], array_map(fn (string $table): array => [$table, DB::table($table)->count()], $tables));
        }

        foreach (array_unique(['local', 'public', (string) config('filesystems.default')]) as $disk) {
            foreach (['filament_exports', 'livewire-tmp'] as $directory) {
                try {
                    $left = config("filesystems.disks.{$disk}") !== null && Storage::disk($disk)->directoryExists($directory);
                } catch (Throwable) {
                    $left = false;
                }

                if ($left) {
                    $this->components->warn("Files of the old panel on the [{$disk}] disk, in [{$directory}]: ".($tables === [] ? 'they could not be deleted, remove them by hand.' : 'they will be deleted.'));
                }
            }
        }
    }

    /**
     * Runs from the scheduler during the day that follows the upgrade.
     */
    private function sweep(): int
    {
        $until = Settings::get('upgrade.timezone.sweep_until');

        if ($until === null || Carbon::parse($until)->isPast()) {
            Settings::forget('upgrade.timezone.sweep_until');

            return self::SUCCESS;
        }

        $corrected = (new TimezoneConversion(DB::connection()))->sweepFutureEvents();

        if ($corrected > 0) {
            $this->components->info("{$corrected} event time(s) written by a 2.x worker were moved to UTC.");
            Settings::set('upgrade.timezone.swept', (int) Settings::get('upgrade.timezone.swept', 0) + $corrected);
        }

        return self::SUCCESS;
    }
}
