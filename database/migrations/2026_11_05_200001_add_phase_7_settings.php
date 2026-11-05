<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * A database seeded before Phase 7 gets the new timers and limits here
 * instead of waiting for a re-seed; stored values are never overwritten.
 */
return new class extends Migration
{
    private const KEYS = [
        'timers' => ['rating_window_days' => 14, 'rating_reveal_days' => 7, 'dispute_response_hours' => 24, 'no_start_hours' => 48],
        'limits' => ['max_dispute_photos' => 4, 'report_hide_count' => 3],
    ];

    public function up(): void
    {
        foreach (self::KEYS as $key => $defaults) {
            $setting = Setting::query()->find($key);

            if ($setting === null) {
                continue;
            }

            $merged = $setting->value + $defaults;

            if ($merged !== $setting->value) {
                $setting->forceFill(['value' => $merged])->save();
            }
        }
    }

    public function down(): void
    {
        foreach (self::KEYS as $key => $defaults) {
            $setting = Setting::query()->find($key);

            if ($setting !== null) {
                $setting->forceFill(['value' => array_diff_key($setting->value, $defaults)])->save();
            }
        }
    }
};
