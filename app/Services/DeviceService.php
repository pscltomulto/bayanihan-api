<?php

namespace App\Services;

use App\Enums\DevicePlatform;
use App\Models\Device;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Push devices: at most 5 per user, an fcm_token belongs to one user.
 */
class DeviceService
{
    public const MAX_PER_USER = 5;

    /**
     * Register or refresh the token for the user. A token registered to another
     * user moves to this one; past the cap, the device seen least recently goes.
     * The device is tied to the access token it was registered with, so signing
     * that token out removes it.
     */
    public function register(User $user, string $fcmToken, DevicePlatform $platform, ?string $appVersion, ?int $accessTokenId): Device
    {
        try {
            return $this->upsert($user, $fcmToken, $platform, $appVersion, $accessTokenId);
        } catch (UniqueConstraintViolationException) {
            // The same token was registered concurrently; the retry finds and moves it.
            return $this->upsert($user, $fcmToken, $platform, $appVersion, $accessTokenId);
        }
    }

    private function upsert(User $user, string $fcmToken, DevicePlatform $platform, ?string $appVersion, ?int $accessTokenId): Device
    {
        return DB::transaction(function () use ($user, $fcmToken, $platform, $appVersion, $accessTokenId): Device {
            // Serialises registrations per user, so the cap holds.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $device = Device::query()->where('fcm_token', $fcmToken)->lockForUpdate()->first() ?? new Device;
            $device->forceFill([
                'user_id' => $user->id,
                'personal_access_token_id' => $accessTokenId,
                'fcm_token' => $fcmToken,
                'platform' => $platform,
                'app_version' => $appVersion,
                'last_seen_at' => now(),
            ])->save();

            $keep = Device::query()->where('user_id', $user->id)
                ->orderByDesc('last_seen_at')->orderByDesc('id')
                ->limit(self::MAX_PER_USER)->pluck('id');

            Device::query()->where('user_id', $user->id)->whereNotIn('id', $keep)->delete();

            return $device;
        });
    }
}
