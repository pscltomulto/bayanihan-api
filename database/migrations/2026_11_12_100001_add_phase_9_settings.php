<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * A database seeded before Phase 9 gets the payment keys here instead of
 * waiting for a re-seed; stored values are never overwritten. An empty
 * settings table is left to the seeder.
 */
return new class extends Migration
{
    private const KEYS = [
        'limits' => ['cash_in_max' => 10000, 'cash_in_daily_max' => 20000, 'max_pending_cash_ins' => 3, 'cash_out_max' => 10000, 'max_payout_accounts' => 3, 'payout_max_retries' => 3],
        'timers' => ['cash_in_expiry_minutes' => 60, 'payout_account_cooldown_hours' => 24, 'failed_payout_refund_hours' => 24],
        'fraud' => ['fast_cash_out_hours' => 24],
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
