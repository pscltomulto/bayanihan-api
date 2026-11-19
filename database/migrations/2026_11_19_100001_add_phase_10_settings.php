<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * A database seeded before Phase 10 gets the purge timer and the retention
 * group here; stored values are never overwritten. An empty settings table is
 * left to the seeder.
 */
return new class extends Migration
{
    private const KEYS = [
        'timers' => ['id_image_purge_days' => 90],
        'retention' => ['invalid_webhook_days' => 30, 'webhook_payload_days' => 180],
    ];

    public function up(): void
    {
        if (! Setting::query()->exists()) {
            return;
        }

        foreach (self::KEYS as $key => $defaults) {
            $setting = Setting::query()->find($key);

            if ($setting === null) {
                (new Setting)->forceFill(['key' => $key, 'value' => $defaults])->save();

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
        Setting::query()->whereKey('retention')->delete();
        $timers = Setting::query()->find('timers');

        if ($timers !== null) {
            $timers->forceFill(['value' => array_diff_key($timers->value, self::KEYS['timers'])])->save();
        }
    }
};
