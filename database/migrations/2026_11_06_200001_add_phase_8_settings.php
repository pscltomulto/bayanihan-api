<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * A database seeded before Phase 8 gets the adjustment keys here instead of
 * waiting for a re-seed; stored values are never overwritten.
 */
return new class extends Migration
{
    private const KEYS = [
        'limits' => ['adjustment_approval_over' => 1000],
        'timers' => ['adjustment_request_hours' => 72],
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
