<?php

namespace Database\Factories;

use App\Enums\DevicePlatform;
use App\Models\Device;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Device>
 */
class DeviceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'fcm_token' => Str::random(22).':APA91'.Str::random(134),
            'platform' => DevicePlatform::Android,
            'app_version' => '1.0.0',
            'last_seen_at' => now(),
        ];
    }
}
