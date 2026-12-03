<?php

namespace App\Support\Upgrade;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Converts every date-time written by 2.x from Rome wall-clock time to UTC.
 *
 * 2.x hard-coded `app.timezone = Europe/Rome`, so every stored date-time is what a clock in Rome
 * showed. 3.0 stores UTC. The conversion is set-based (one UPDATE per table, a CASE per column with
 * one branch per daylight-saving period), transactional per table and resumable: a table that was
 * converted is recorded and never converted twice.
 *
 * Wall-clock times that happened twice (the hour repeated on the last Sunday of October) are read
 * as their first occurrence; times that never existed (the hour skipped in March) are read with the
 * offset in force before the change — the same choices PHP makes.
 */
final class TimezoneConversion
{
    public const string LEGACY_ZONE = 'Europe/Rome';

    public const string PROGRESS_KEY = 'upgrade.timezone.tables';

    public const string COMPLETED_KEY = 'upgrade.timezone.completed';

    /** Tables created by 3.0 before the conversion runs: they already hold UTC. */
    private const array EXCLUDED_TABLES = ['migrations', 'settings', 'passkeys'];

    /** Columns that record something that happened: a value in the future can only be a legacy write. */
    private const array EVENT_COLUMNS = [
        'created_at', 'updated_at', 'deleted_at', 'sent_at', 'failed_at', 'opened_at', 'clicked_at', 'detected_at',
        'confirmed_at', 'unsubscribed_at', 'read_at', 'last_used_at', 'email_verified_at', 'completed_at',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly string $legacyZone = self::LEGACY_ZONE,
    ) {}

    /**
     * Date-time columns of every application table, discovered from the live schema.
     *
     * @return array<string, array<string, 'wall'|'instant'|'absolute'>> table => column => kind
     */
    public function targets(): array
    {
        $prefix = $this->db->getTablePrefix();
        $schema = $this->db->getSchemaBuilder();
        $targets = [];

        foreach ($schema->getTables() as $table) {
            $name = $table['name'];
            if ($prefix !== '') {
                if (! str_starts_with($name, $prefix)) {
                    continue;
                }
                $name = substr($name, strlen($prefix));
            }
            if (in_array($name, self::EXCLUDED_TABLES, true) || str_starts_with($name, 'sqlite_')) {
                continue;
            }

            $columns = [];
            foreach ($schema->getColumns($name) as $column) {
                $kind = $this->kind(strtolower((string) $column['type_name']), strtolower((string) $column['type']));
                if ($kind !== null) {
                    $columns[$column['name']] = $kind;
                }
            }
            if ($columns !== []) {
                $targets[$name] = $columns;
            }
        }

        ksort($targets);

        return $targets;
    }

    /**
     * Converts every table that has not been converted yet.
     *
     * @return array{zone: string, mode: string, tables: array<string, int>, skipped: list<string>, already_done: list<string>}
     */
    public function run(): array
    {
        $done = $this->progress();
        $summary = ['zone' => $this->legacyZone, 'mode' => 'shift', 'tables' => [], 'skipped' => [], 'already_done' => $done];

        // Once finished it never runs again: tables created later by 3.0 hold UTC from the start.
        if ($this->db->table('settings')->where('key', self::COMPLETED_KEY)->exists()) {
            return $summary;
        }

        $mysql = $this->isMysql();

        if ($mysql) {
            // 2.x connections never set a session zone: read and write exactly as they did.
            $this->db->statement('SET SESSION time_zone = @@GLOBAL.time_zone');
        }

        try {
            if ($mysql) {
                $summary['mode'] = $this->mysqlMode();
            }

            foreach ($this->targets() as $table => $columns) {
                if (in_array($table, $done, true)) {
                    continue;
                }

                $this->db->transaction(function () use ($table, $columns, &$done, &$summary): void {
                    $convertible = [];
                    foreach ($columns as $column => $kind) {
                        if ($kind === 'absolute' || ($kind === 'instant' && $summary['mode'] === 'aligned')) {
                            $summary['skipped'][] = "{$table}.{$column}";

                            continue;
                        }
                        $convertible[$column] = $kind;
                    }

                    $summary['tables'][$table] = $this->convertTable($table, $convertible);
                    $done[] = $table;
                    $this->saveProgress($done);
                });
            }
        } finally {
            if ($mysql) {
                $this->db->statement("SET SESSION time_zone = '+00:00'");
            }
        }

        $this->db->table('settings')->insert(['key' => self::COMPLETED_KEY, 'value' => json_encode(gmdate('c'))]);

        return $summary;
    }

    /**
     * Fixes event times written by a 2.x worker that was still running while (or after) its table was
     * converted: such a row holds Rome time in a UTC column, which puts the event in the future.
     *
     * @return int rows corrected
     */
    public function sweepFutureEvents(int $toleranceMinutes = 30): int
    {
        $threshold = Carbon::now('UTC')->addMinutes($toleranceMinutes)->format('Y-m-d H:i:s');
        $corrected = 0;
        // Only the tables 2.x knew: a 2.x worker cannot have written to the ones 3.0 created.
        $converted = $this->progress();

        foreach ($this->targets() as $table => $columns) {
            if (! in_array($table, $converted, true)) {
                continue;
            }

            foreach (array_keys($columns) as $column) {
                if (! in_array($column, self::EVENT_COLUMNS, true)) {
                    continue;
                }
                $wrapped = $this->db->getQueryGrammar()->wrap($column);
                $max = $this->db->table($table)->where($column, '>', $threshold)->max($column);
                if ($max === null) {
                    continue;
                }
                $corrected += $this->db->update(
                    'UPDATE '.$this->db->getQueryGrammar()->wrapTable($table)
                    ." SET {$wrapped} = ".$this->caseExpression($wrapped, 'wall', $threshold, (string) $max)
                    ." WHERE {$wrapped} > ?",
                    [$threshold],
                );
            }
        }

        return $corrected;
    }

    /**
     * The offset in force at the start of a wall-clock range and every change inside it.
     *
     * @return array{first: int, changes: list<array{before: string, offset: int}>}
     *                                                                              `changes[n].before` is the first wall-clock time that belongs to the next period;
     *                                                                              `changes[n].offset` is the offset (seconds east of UTC) from there on.
     */
    public static function boundaries(string $zone, string $minWall, string $maxWall): array
    {
        $utc = new DateTimeZone('UTC');
        $from = (new DateTimeImmutable($minWall, $utc))->getTimestamp() - 2 * 86400;
        $to = (new DateTimeImmutable($maxWall, $utc))->getTimestamp() + 2 * 86400;

        $transitions = (new DateTimeZone($zone))->getTransitions($from, $to);
        if ($transitions === false || $transitions === []) {
            throw new RuntimeException("No time-zone data for {$zone}.");
        }

        $first = (int) array_shift($transitions)['offset'];
        $previous = $first;
        $changes = [];

        foreach ($transitions as $transition) {
            $offset = (int) $transition['offset'];
            if ($offset === $previous) {
                continue;
            }
            $changes[] = [
                'before' => gmdate('Y-m-d H:i:s', $transition['ts'] + max($previous, $offset)),
                'offset' => $offset,
            ];
            $previous = $offset;
        }

        return ['first' => $first, 'changes' => $changes];
    }

    /**
     * @param  array<string, 'wall'|'instant'>  $columns
     */
    private function convertTable(string $table, array $columns): int
    {
        $assignments = [];

        foreach ($columns as $column => $kind) {
            $wrapped = $this->db->getQueryGrammar()->wrap($column);
            // SQLite stores text: look only at values it can read as a date-time.
            $readable = $this->db->getDriverName() === 'sqlite' ? "CASE WHEN datetime({$wrapped}) IS NOT NULL THEN {$wrapped} END" : $wrapped;
            $range = $this->db->table($table)->selectRaw("MIN({$readable}) as low, MAX({$readable}) as high")->first();
            if ($range === null || $range->low === null) {
                continue;
            }
            $assignments[] = "{$wrapped} = ".$this->caseExpression($wrapped, $kind, (string) $range->low, (string) $range->high);
        }

        if ($assignments === []) {
            return 0;
        }

        return $this->db->update('UPDATE '.$this->db->getQueryGrammar()->wrapTable($table).' SET '.implode(', ', $assignments));
    }

    private function caseExpression(string $wrapped, string $kind, string $low, string $high): string
    {
        $boundaries = self::boundaries($this->legacyZone, substr($low, 0, 19), substr($high, 0, 19));

        $branches = '';
        if ($this->db->getDriverName() === 'sqlite') {
            // Never lose a value SQLite cannot parse as a date-time.
            $branches .= " WHEN {$wrapped} IS NOT NULL AND datetime({$wrapped}) IS NULL THEN {$wrapped}";
        }

        $offset = $boundaries['first'];
        foreach ($boundaries['changes'] as $change) {
            $branches .= " WHEN {$wrapped} < '{$change['before']}' THEN ".$this->shifted($wrapped, $kind, $offset);
            $offset = $change['offset'];
        }

        // Every value of the column inside one period: a plain shift (CASE needs at least one WHEN).
        if ($branches === '') {
            return $this->shifted($wrapped, $kind, $offset);
        }

        return 'CASE'.$branches.' ELSE '.$this->shifted($wrapped, $kind, $offset).' END';
    }

    /**
     * SQL for "this wall-clock value, `offset` seconds earlier" — i.e. the same moment in UTC.
     */
    private function shifted(string $wrapped, string $kind, int $offset): string
    {
        return match ($this->db->getDriverName()) {
            'sqlite' => "datetime({$wrapped}, '".sprintf('%+d', -$offset)." seconds')",
            'pgsql' => "{$wrapped} - interval '{$offset} seconds'",
            default => $kind === 'instant'
                // A TIMESTAMP stores an instant computed from the session zone: hand MySQL the wall-clock
                // time that, in the session zone, is the UTC moment we want.
                ? "CONVERT_TZ({$wrapped} - INTERVAL {$offset} SECOND, '+00:00', @@session.time_zone)"
                : "{$wrapped} - INTERVAL {$offset} SECOND",
        };
    }

    /**
     * @return 'wall'|'instant'|'absolute'|null
     */
    private function kind(string $typeName, string $type): ?string
    {
        return match ($this->db->getDriverName()) {
            'sqlite' => in_array($typeName, ['datetime', 'timestamp'], true) ? 'wall' : null,
            'pgsql' => match (true) {
                $typeName === 'timestamptz' || str_contains($type, 'with time zone') && ! str_contains($type, 'without') => 'absolute',
                $typeName === 'timestamp' => 'wall',
                default => null,
            },
            default => match ($typeName) {
                'timestamp' => 'instant',
                'datetime' => 'wall',
                default => null,
            },
        };
    }

    /**
     * How MySQL turned the wall-clock times 2.x sent into instants.
     *
     * @return 'aligned'|'shift' `aligned`: the server already read them as Rome time, so the stored instants
     *                           are right; `shift`: it read them in another zone (usually UTC).
     */
    private function mysqlMode(): string
    {
        $probe = $this->db->selectOne("SELECT CONVERT_TZ('2026-01-15 12:00:00', '+00:00', @@session.time_zone) AS probe");
        if ($probe === null || $probe->probe === null) {
            throw new RuntimeException('The database server cannot convert times for its own time zone (time zone tables missing): timestamps cannot be converted to UTC.');
        }

        $zone = new DateTimeZone($this->legacyZone);
        $year = (int) gmdate('Y');

        for ($y = 2024; $y <= $year + 1; $y++) {
            foreach (["{$y}-01-15 12:00:00", "{$y}-07-15 12:00:00"] as $wall) {
                $server = (int) $this->db->selectOne('SELECT UNIX_TIMESTAMP(?) AS ts', [$wall])->ts;
                if ($server !== (new DateTimeImmutable($wall, $zone))->getTimestamp()) {
                    return 'shift';
                }
            }
        }

        return 'aligned';
    }

    private function isMysql(): bool
    {
        return in_array($this->db->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * @return list<string>
     */
    private function progress(): array
    {
        $value = $this->db->table('settings')->where('key', self::PROGRESS_KEY)->value('value');

        return $value === null ? [] : (array) json_decode((string) $value, true);
    }

    /**
     * @param  list<string>  $tables
     */
    private function saveProgress(array $tables): void
    {
        $this->db->table('settings')->updateOrInsert(['key' => self::PROGRESS_KEY], ['value' => json_encode(array_values($tables))]);
    }
}
