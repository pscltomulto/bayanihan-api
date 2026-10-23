<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Cached reader for the JSON settings groups (fees, limits, timers, ...).
 *
 * Every group is loaded once per process and served from memory until
 * flush() is called, so whoever changes a setting row must flush.
 */
final class Settings
{
    /**
     * @var array<string, array<string, mixed>>|null
     */
    private static ?array $cache = null;

    /**
     * Read a value with dot notation, e.g. Settings::get('fees.rate_percent').
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        self::$cache ??= Setting::query()->get()
            ->mapWithKeys(fn (Setting $setting) => [$setting->key => $setting->value])
            ->all();

        return data_get(self::$cache, $key, $default);
    }

    /**
     * Drop the cache; the next get() reloads every group.
     */
    public static function flush(): void
    {
        self::$cache = null;
    }
}
