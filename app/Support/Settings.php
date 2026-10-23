<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Cached reader for the JSON settings groups (fees, limits, timers, ...).
 *
 * Every group is loaded once per process and served from memory until
 * flush(). Saving or deleting a Setting model, once committed, flushes the
 * local cache and bumps a version stamp in the shared cache store (a missing
 * stamp also forces a reload); other long-lived processes (queue
 * workers) compare that stamp once per job (revalidate() runs before each job)
 * and reload when it changed. A write that bypasses the model (DB::table) is
 * not seen until flush() or the next version bump.
 */
final class Settings
{
    public const VERSION_KEY = 'settings.version';

    /**
     * @var array<string, array<string, mixed>>|null
     */
    private static ?array $cache = null;

    private static mixed $version = null;

    private static bool $versionChecked = false;

    /**
     * Read a value with dot notation, e.g. Settings::get('fees.rate_percent').
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        if (! self::$versionChecked) {
            self::$versionChecked = true;
            $version = Cache::get(self::VERSION_KEY);

            // A missing stamp (cache cleared or never set) means "unknown": reload.
            if ($version === null || $version !== self::$version) {
                self::$cache = null;
                self::$version = $version;
            }
        }

        self::$cache ??= Setting::query()->get()
            ->mapWithKeys(fn (Setting $setting) => [$setting->key => $setting->value])
            ->all();

        return data_get(self::$cache, $key, $default);
    }

    /**
     * Drop the local cache; the next get() reloads every group.
     */
    public static function flush(): void
    {
        self::$cache = null;
        self::$versionChecked = false;
    }

    /**
     * A setting changed: flush here and tell every other process to reload.
     */
    public static function bumpVersion(): void
    {
        Cache::forever(self::VERSION_KEY, (string) Str::ulid());
        self::flush();
    }

    /**
     * Compare the version stamp again on the next get() (once per job).
     */
    public static function revalidate(): void
    {
        self::$versionChecked = false;
    }
}
