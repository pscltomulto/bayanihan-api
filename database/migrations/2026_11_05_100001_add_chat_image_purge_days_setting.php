<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * PurgeChatImages reads timers.chat_image_purge_days, so a database seeded
 * before the key existed gets it here instead of waiting for a re-seed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $timers = Setting::query()->find('timers');

        if ($timers !== null && ! array_key_exists('chat_image_purge_days', $timers->value)) {
            $timers->forceFill(['value' => $timers->value + ['chat_image_purge_days' => 30]])->save();
        }
    }

    public function down(): void
    {
        $timers = Setting::query()->find('timers');

        if ($timers !== null && array_key_exists('chat_image_purge_days', $timers->value)) {
            $value = $timers->value;
            unset($value['chat_image_purge_days']);
            $timers->forceFill(['value' => $value])->save();
        }
    }
};
