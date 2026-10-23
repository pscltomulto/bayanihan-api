<?php

namespace Database\Seeders;

use App\Enums\UserStatus;
use App\Models\User;
use App\Models\UserStats;
use App\Models\Wallet;
use Illuminate\Database\Seeder;

/**
 * The closed system user that owns the platform (fee) wallet (decision 0001 #5).
 */
class PlatformUserSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::query()->firstOrCreate(
            ['phone' => config('bayanihan.platform_user_phone')],
            ['display_name' => 'Bayanihan', 'status' => UserStatus::Closed],
        );

        if (! Wallet::query()->whereKey($user->id)->exists()) {
            $wallet = new Wallet;
            $wallet->user_id = $user->id;
            $wallet->save();
        }

        UserStats::query()->firstOrCreate(['user_id' => $user->id]);
    }
}
