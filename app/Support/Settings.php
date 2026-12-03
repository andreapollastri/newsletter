<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runtime settings stored in the `settings` table (key → JSON value).
 *
 * Read on every request, so the whole table is loaded once per process. It is safe to call
 * before the table exists (first boot of an upgraded installation, before `migrate`).
 */
final class Settings
{
    /** @var array<string, mixed>|null */
    private static ?array $loaded = null;

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();

        return array_key_exists($key, $all) && $all[$key] !== null ? $all[$key] : $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        return (bool) self::get($key, $default);
    }

    public static function set(string $key, mixed $value): void
    {
        DB::table('settings')->updateOrInsert(
            ['key' => $key],
            ['value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => now()],
        );

        if (self::$loaded !== null) {
            self::$loaded[$key] = $value;
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function setMany(array $values): void
    {
        foreach ($values as $key => $value) {
            self::set($key, $value);
        }
    }

    public static function forget(string $key): void
    {
        DB::table('settings')->where('key', $key)->delete();
        unset(self::$loaded[$key]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        try {
            return self::$loaded = DB::table('settings')
                ->pluck('value', 'key')
                ->map(fn (?string $value): mixed => $value === null ? null : json_decode($value, true))
                ->all();
        } catch (Throwable) {
            // No table yet (the first boot of an upgraded installation, before `migrate`).
            return [];
        }
    }

    public static function flush(): void
    {
        self::$loaded = null;
    }
}
