<?php

namespace Database\Seeders;

use App\Enums\UserStatus;
use App\Models\User;
use App\Models\UserStats;
use App\Models\Wallet;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The closed system user that owns the platform (fee) wallet (decision 0001 #5).
 * Its wallet is cash-out frozen: fees leave it only through an admin adjustment.
 */
class PlatformUserSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $phone = config('bayanihan.platform_user_phone');

            // withTrashed: a soft-deleted platform user still owns the phone (unique), so never create a second one.
            $user = User::withTrashed()->where('phone', $phone)->first();

            if ($user === null) {
                $user = new User;
                $user->forceFill(['phone' => $phone, 'display_name' => 'Bayanihan', 'status' => UserStatus::Closed])->save();
            }

            if (! Wallet::query()->whereKey($user->id)->exists()) {
                $wallet = new Wallet;
                $wallet->user_id = $user->id;
                $wallet->cash_out_frozen = true;
                $wallet->save();
            }

            if (! UserStats::query()->whereKey($user->id)->exists()) {
                $stats = new UserStats;
                $stats->user_id = $user->id;
                $stats->save();
            }
        });
    }
}
