<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

/**
 * Starting values for the settings groups (database.md; fees use
 * rate_percent per decision 0001 #2). Existing rows are left alone, so
 * re-seeding never overwrites values the owner changed;
 * new keys are merged into existing rows.
 */
class SettingSeeder extends Seeder
{
    private const SETTINGS = [
        'fees' => ['rate_percent' => 5, 'min' => 10, 'cash_out_fee' => 15, 'cash_out_min' => 100, 'cash_in_min' => 50, 'cash_outs_per_day' => 1],
        'limits' => ['tier1_max_task' => 1000, 'tier2_max_task' => 5000, 'task_min' => 50, 'max_applicants' => 15, 'max_shortlist' => 5, 'max_questions' => 3, 'max_reopens' => 2, 'max_open_tasks_per_user' => 5, 'otp_per_phone_hour' => 3, 'otp_per_device_hour' => 5, 'otp_per_ip_hour' => 20, 'otp_verify_per_phone_hour' => 10, 'otp_verify_per_ip_hour' => 30, 'otp_verify_fail_per_phone_day' => 20, 'otp_global_hour' => 300, 'otp_global_day' => 2000, 'task_deadline_min_minutes' => 60, 'task_deadline_max_days' => 30, 'max_task_photos' => 4, 'max_application_photos' => 3, 'max_proof_photos' => 4, 'max_dispute_photos' => 4, 'report_hide_count' => 3, 'adjustment_approval_over' => 1000, 'cash_in_max' => 10000, 'cash_in_daily_max' => 20000, 'max_pending_cash_ins' => 3, 'cash_out_max' => 10000, 'max_payout_accounts' => 3, 'payout_max_retries' => 3],
        'timers' => ['auto_release_hours' => 24, 'dispute_hours' => 72, 'pick_reminder_hours' => 24, 'chat_lock_days' => 7, 'pin_hide_days' => 7, 'deadline_reminder_hours' => 6, 'auto_release_warning_hours' => 2, 'chat_image_purge_days' => 30, 'rating_window_days' => 14, 'rating_reveal_days' => 7, 'dispute_response_hours' => 24, 'no_start_hours' => 48, 'no_start_min_hours' => 2, 'cancel_request_cooldown_hours' => 12, 'adjustment_request_hours' => 72, 'cash_in_expiry_minutes' => 60, 'payout_account_cooldown_hours' => 24, 'failed_payout_refund_hours' => 24, 'id_image_purge_days' => 90],
        'location' => ['approx_offset_min_m' => 100, 'approx_offset_max_m' => 300, 'checkin_flag_m' => 500],
        'app' => ['min_app_version' => '1.0.0', 'maintenance_mode' => false],
        'fraud' => ['pair_tasks' => 3, 'pair_days' => 30, 'fast_cash_out_hours' => 24],
        'retention' => ['invalid_webhook_days' => 30, 'webhook_payload_days' => 180],
    ];

    /**
     * Defaults that changed after rows were seeded: [old, new]. A stored value
     * equal to the old default was never edited by the owner, so it moves to
     * the new one; any other stored value is kept.
     */
    private const REPLACED_DEFAULTS = [
        'limits' => ['max_applicants' => [30, 15]],
    ];

    public function run(): void
    {
        foreach (self::SETTINGS as $key => $value) {
            $setting = Setting::query()->find($key);

            if ($setting === null) {
                (new Setting)->forceFill(['key' => $key, 'value' => $value])->save();

                continue;
            }

            $stored = $setting->value;

            foreach (self::REPLACED_DEFAULTS[$key] ?? [] as $name => [$old, $new]) {
                if (($stored[$name] ?? null) === $old) {
                    $stored[$name] = $new;
                }
            }

            // Add keys introduced since the row was created; never overwrite a stored value.
            $merged = $stored + $value;

            if ($merged !== $setting->value) {
                $setting->forceFill(['value' => $merged])->save();
            }
        }
    }
}
