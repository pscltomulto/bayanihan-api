<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * TaskService reads timers.cancel_request_cooldown_hours, so a database seeded
 * before the key existed gets it here instead of waiting for a re-seed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $timers = Setting::query()->find('timers');

        if ($timers !== null && ! array_key_exists('cancel_request_cooldown_hours', $timers->value)) {
            $timers->forceFill(['value' => $timers->value + ['cancel_request_cooldown_hours' => 12]])->save();
        }
    }

    public function down(): void
    {
        $timers = Setting::query()->find('timers');

        if ($timers !== null && array_key_exists('cancel_request_cooldown_hours', $timers->value)) {
            $value = $timers->value;
            unset($value['cancel_request_cooldown_hours']);
            $timers->forceFill(['value' => $value])->save();
        }
    }
};
