<?php

namespace App\Jobs;

use App\Enums\AdminRole;
use App\Enums\PaymentProvider;
use App\Mail\SettlementMismatch;
use App\Models\AdminUser;
use App\Services\SettlementService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

/**
 * The daily settlement check (decision 0009 Q12): compares yesterday in
 * Manila with the provider's report and, only when something differs or a
 * webhook event needs a person, queues one mail per active owner and admin.
 * Decides nothing and writes nothing.
 */
class CheckSettlements implements ShouldQueue
{
    use Queueable;

    public function handle(SettlementService $settlements): void
    {
        if (! config('bayanihan.payments_live')) {
            return;
        }

        $day = SettlementService::day();
        $provider = PaymentProvider::from((string) config('bayanihan.payments.driver'));
        $comparison = $settlements->compare($provider, $day);

        if ($comparison['mismatches'] === [] && $comparison['webhook_problems'] === []) {
            return;
        }

        AdminUser::query()
            ->where('active', true)
            ->whereIn('role', [AdminRole::Owner->value, AdminRole::Admin->value])
            ->orderBy('id')
            ->each(fn (AdminUser $staff) => Mail::to($staff->email)->queue(new SettlementMismatch($day->format('Y-m-d'), $provider->value, $comparison)));
    }
}
