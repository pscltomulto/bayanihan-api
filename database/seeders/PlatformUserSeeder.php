<?php

namespace Database\Seeders;

use App\Enums\UserStatus;
use App\Models\User;
use App\Models\UserStats;
use App\Services\WalletService;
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

            $wallet = app(WalletService::class)->openWallet($user, cashOutFrozen: true);

            if (! $wallet->cash_out_frozen) {
                // Only WalletService writes wallets (golden rule 1), so report it instead of fixing it.
                $this->command?->warn('The platform wallet is not cash-out frozen; freeze it through the admin console.');
            }

            if (! UserStats::query()->whereKey($user->id)->exists()) {
                $stats = new UserStats;
                $stats->user_id = $user->id;
                $stats->save();
            }
        });
    }
}
