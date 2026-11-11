<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * A database seeded before Phase 8b gets the fraud group here instead of
 * waiting for a re-seed; stored values are never overwritten. An empty
 * settings table is left to the seeder.
 */
return new class extends Migration
{
    private const DEFAULTS = ['pair_tasks' => 3, 'pair_days' => 30];

    public function up(): void
    {
        if (! Setting::query()->exists()) {
            return;
        }

        $setting = Setting::query()->find('fraud');

        if ($setting === null) {
            (new Setting)->forceFill(['key' => 'fraud', 'value' => self::DEFAULTS])->save();

            return;
        }

        $merged = $setting->value + self::DEFAULTS;

        if ($merged !== $setting->value) {
            $setting->forceFill(['value' => $merged])->save();
        }
    }

    public function down(): void
    {
        Setting::query()->whereKey('fraud')->delete();
    }
};
