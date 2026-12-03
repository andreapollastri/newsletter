<?php

namespace App\Support;

use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Carbon;

/**
 * Timestamps are stored in UTC; people read them in a zone.
 *
 * The organisation zone is a setting; a user may override it with a named zone or follow the browser.
 */
final class Timezones
{
    public const string BROWSER = 'browser';

    public const string STORAGE = 'UTC';

    public static function organisation(): string
    {
        $zone = Settings::get('organisation.timezone');

        return self::isValid($zone) ? $zone : self::STORAGE;
    }

    /**
     * The zone to use on the server for this user (reports, exports, emails).
     * "Same as my browser" cannot be known here, so it falls back to the organisation zone.
     */
    public static function forUser(?User $user): string
    {
        $zone = $user?->timezone;

        return $zone !== self::BROWSER && self::isValid($zone) ? $zone : self::organisation();
    }

    public static function isValid(mixed $zone): bool
    {
        return is_string($zone) && $zone !== '' && in_array($zone, DateTimeZone::listIdentifiers(), true);
    }

    /**
     * @return list<string>
     */
    public static function identifiers(): array
    {
        return DateTimeZone::listIdentifiers();
    }

    /**
     * The UTC instants that bound a range of calendar days in a zone.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function dayRangeInUtc(string $fromDate, string $toDate, string $zone): array
    {
        return [
            Carbon::parse($fromDate, $zone)->startOfDay()->utc(),
            Carbon::parse($toDate, $zone)->endOfDay()->utc(),
        ];
    }

    /**
     * Splits a UTC range into the stretches during which the zone keeps one offset.
     *
     * @return list<array{from: Carbon, to: Carbon, offset: int}>
     */
    public static function offsetPeriods(string $zone, Carbon $fromUtc, Carbon $toUtc): array
    {
        $tz = new DateTimeZone($zone);
        $periods = [];
        $cursor = $fromUtc->copy()->utc();
        $end = $toUtc->copy()->utc();

        $transitions = $tz->getTransitions($cursor->getTimestamp(), $end->getTimestamp()) ?: [];
        // The first entry describes the offset in force at the start of the range.
        array_shift($transitions);

        foreach ($transitions as $transition) {
            $at = Carbon::createFromTimestampUTC($transition['ts']);
            if ($at->lessThanOrEqualTo($cursor)) {
                continue;
            }
            $periods[] = ['from' => $cursor->copy(), 'to' => $at->copy()->subSecond(), 'offset' => self::offsetAt($tz, $cursor)];
            $cursor = $at;
        }

        $periods[] = ['from' => $cursor->copy(), 'to' => $end->copy(), 'offset' => self::offsetAt($tz, $cursor)];

        return $periods;
    }

    /**
     * SQL that yields the calendar date of a UTC column once shifted by a fixed offset.
     */
    public static function dateExpression(Connection $connection, string $column, int $offsetSeconds): string
    {
        $column = $connection->getQueryGrammar()->wrap($column);

        return match ($connection->getDriverName()) {
            'sqlite' => "date({$column}, '".sprintf('%+d', $offsetSeconds)." seconds')",
            'pgsql' => "to_char({$column} + interval '{$offsetSeconds} seconds', 'YYYY-MM-DD')",
            default => "DATE_FORMAT({$column} + INTERVAL {$offsetSeconds} SECOND, '%Y-%m-%d')",
        };
    }

    /**
     * Counts rows per calendar day of a zone, for a column that holds UTC.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<*>|\Illuminate\Database\Query\Builder  $query
     * @return array<string, int> date (Y-m-d) => count, ordered by date, days without rows omitted
     */
    public static function countByDay($query, string $column, Carbon $fromUtc, Carbon $toUtc, string $zone): array
    {
        $counts = [];

        foreach (self::offsetPeriods($zone, $fromUtc, $toUtc) as $period) {
            $day = self::dateExpression($query->getConnection(), $column, $period['offset']);

            $rows = (clone ($query instanceof EloquentBuilder ? $query->toBase() : $query))
                ->whereBetween($column, [$period['from'], $period['to']])
                ->selectRaw("{$day} as bucket, COUNT(*) as aggregate")
                ->groupByRaw($day)
                ->get();

            foreach ($rows as $row) {
                $counts[(string) $row->bucket] = ($counts[(string) $row->bucket] ?? 0) + (int) $row->aggregate;
            }
        }

        ksort($counts);

        return $counts;
    }

    private static function offsetAt(DateTimeZone $zone, Carbon $instant): int
    {
        return $zone->getOffset(new DateTimeImmutable('@'.$instant->getTimestamp()));
    }
}
