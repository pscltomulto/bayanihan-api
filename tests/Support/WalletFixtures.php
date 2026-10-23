<?php

namespace Tests\Support;

use App\Enums\CashInStatus;
use App\Enums\CashOutStatus;
use App\Models\AdminUser;
use App\Models\CashIn;
use App\Models\CashOut;
use App\Models\Dispute;
use App\Models\LedgerEntry;
use App\Models\Task;
use App\Models\User;
use App\Models\Wallet;
use App\Services\FeeCalculator;
use App\Services\LedgerGroup;
use App\Services\WalletService;
use App\Support\Settings;
use Database\Seeders\PlatformUserSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Test-only setup for the Phase 2 wallet tests.
 *
 * Balances are only ever given to a wallet through the real WalletService
 * (a paid cash-in credited by creditCashIn), never by writing wallets
 * directly. The one exception is freezeCashOut(), which flips a flag that
 * no Phase 2 service owns yet (fraud review comes later) and moves no money.
 */
final class WalletFixtures
{
    /**
     * Seed the fees settings and the platform user + frozen platform wallet,
     * and drop any cached settings.
     */
    public static function boot(): void
    {
        (new SettingSeeder)->run();
        (new PlatformUserSeeder)->run();
        Settings::flush();
    }

    public static function service(): WalletService
    {
        return app(WalletService::class);
    }

    public static function fees(): FeeCalculator
    {
        return app(FeeCalculator::class);
    }

    public static function platform(): User
    {
        return User::query()->where('phone', config('bayanihan.platform_user_phone'))->firstOrFail();
    }

    public static function user(): User
    {
        return User::factory()->tier1()->create();
    }

    public static function admin(): AdminUser
    {
        return AdminUser::factory()->create();
    }

    public static function wallet(User|int $user): Wallet
    {
        $id = $user instanceof User ? $user->id : $user;

        return Wallet::query()->findOrFail($id);
    }

    /**
     * A paid cash-in for the user, not yet credited.
     */
    public static function paidCashIn(User $user, int $points): CashIn
    {
        return CashIn::factory()->create([
            'user_id' => $user->id,
            'points' => $points,
            'amount_charged_centavos' => $points * 100,
            'status' => CashInStatus::Paid,
            'paid_at' => now(),
        ]);
    }

    /**
     * Give a user spendable points the only legal way: credit a paid cash-in.
     */
    public static function fund(User $user, int $points): CashIn
    {
        $cashIn = self::paidCashIn($user, $points);
        self::service()->creditCashIn($cashIn, "cashin:{$cashIn->id}");

        return $cashIn;
    }

    /**
     * A task of the given points (fee fixed at posting with the 5%/min 10 rule),
     * optionally with an accepted worker.
     */
    public static function task(User $poster, int $points, ?User $worker = null, ?int $fee = null): Task
    {
        return Task::factory()->create([
            'poster_id' => $poster->id,
            'barangay_id' => $poster->barangay_id,
            'worker_id' => $worker?->id,
            'points' => $points,
            'fee' => $fee ?? max(intdiv($points * 5, 100), 10),
        ]);
    }

    /**
     * A funded poster with the task's points locked in escrow.
     */
    public static function lockedTask(int $points = 200, bool $withWorker = true, int $extraFunds = 0): Task
    {
        $poster = self::user();
        self::fund($poster, $points + $extraFunds);
        $task = self::task($poster, $points, $withWorker ? self::user() : null);
        self::service()->lockForTask($task, "lock:task:{$task->id}");

        return $task->fresh();
    }

    public static function dispute(Task $task): Dispute
    {
        return Dispute::factory()->create(['task_id' => $task->id, 'opened_by' => $task->poster_id]);
    }

    /**
     * A requested cash-out row (not yet debited).
     */
    public static function cashOut(User $user, int $points, int $fee = 15): CashOut
    {
        return CashOut::factory()->create([
            'user_id' => $user->id,
            'points' => $points,
            'fee' => $fee,
            'net_amount' => $points - $fee,
        ]);
    }

    /**
     * What CashOutService will do after completeCashOut / reverseCashOut:
     * record the payout outcome on the cash_outs row (the wallet service never
     * changes statuses).
     */
    public static function markCashOut(CashOut $cashOut, CashOutStatus $status): void
    {
        $cashOut->forceFill([
            'status' => $status,
            'paid_at' => $status === CashOutStatus::Paid ? now() : null,
        ])->save();
    }

    /**
     * Fraud-review flag; no Phase 2 service owns it, and it moves no points.
     */
    public static function freezeCashOut(User $user): void
    {
        DB::table('wallets')->where('user_id', $user->id)->update(['cash_out_frozen' => true]);
    }

    /**
     * Rows of a group in insertion order as [type, wallet_user_id, bucket, amount, balance_after].
     *
     * @return list<array{0: string, 1: int, 2: string, 3: int, 4: int}>
     */
    public static function legs(LedgerGroup|string $group): array
    {
        $ulid = $group instanceof LedgerGroup ? $group->groupUlid : $group;

        return LedgerEntry::query()->where('group_ulid', $ulid)->orderBy('id')->get()
            ->map(fn (LedgerEntry $e) => [$e->type->value, (int) $e->wallet_user_id, $e->bucket->value, $e->amount, $e->balance_after])
            ->values()->all();
    }

    public static function groupSum(LedgerGroup|string $group): int
    {
        $ulid = $group instanceof LedgerGroup ? $group->groupUlid : $group;

        return (int) LedgerEntry::query()->where('group_ulid', $ulid)->sum('amount');
    }

    /**
     * @return list<string>
     */
    public static function keys(LedgerGroup|string $group): array
    {
        $ulid = $group instanceof LedgerGroup ? $group->groupUlid : $group;

        return LedgerEntry::query()->where('group_ulid', $ulid)->orderBy('id')->pluck('idempotency_key')->all();
    }

    /**
     * Balances + version of every wallet, for "nothing changed" assertions.
     *
     * @return array<int, array<string, int|bool>>
     */
    public static function snapshot(): array
    {
        return Wallet::query()->orderBy('user_id')->get()
            ->mapWithKeys(fn (Wallet $w) => [$w->user_id => [
                'available' => $w->available,
                'locked' => $w->locked,
                'pending_cash_out' => $w->pending_cash_out,
                'lifetime_earned' => $w->lifetime_earned,
                'lifetime_cash_in' => $w->lifetime_cash_in,
                'version' => $w->version,
            ]])->all();
    }

    /**
     * Ledger row count + wallet snapshot.
     *
     * @return array{rows: int, wallets: array<int, array<string, int|bool>>}
     */
    public static function state(): array
    {
        return ['rows' => LedgerEntry::query()->count(), 'wallets' => self::snapshot()];
    }
}
