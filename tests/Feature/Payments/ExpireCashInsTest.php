<?php

use App\Enums\CashInStatus;
use App\Jobs\ExpireCashIns;
use App\Jobs\RefundFailedPayouts;
use App\Jobs\ReprocessPaymentWebhooks;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\WalletFixtures as WF;

/*
| Plan task 6: ExpireCashIns (every 5 minutes) moves a pending cash-in to
| expired once it is 10 minutes past expires_at, with a conditional UPDATE and
| no wallet lock; a rerun changes nothing and paid or failed cash-ins are never
| touched. Also the schedule of the three Phase 9 jobs (tasks 6, 7, 9).
*/

beforeEach(fn () => PF::boot());

function expireCashIns(): void
{
    app()->call([new ExpireCashIns, 'handle']);
}

function paymentsScheduled(string $job): ?Event
{
    return collect(app(Schedule::class)->events())->first(fn (Event $event) => $event->description === $job);
}

it('expires a pending cash-in more than 10 minutes past expires_at, with failure_reason expired', function () {
    $this->freezeSecond();
    $cashIn = PF::pendingCashIn(PF::tierOne(), 500, ['expires_at' => now()->subMinutes(10)->subSecond()]);

    expireCashIns();

    expect($cashIn->fresh()->status)->toBe(CashInStatus::Expired)
        ->and($cashIn->fresh()->failure_reason)->toBe('expired');
});

it('leaves a pending cash-in within the 10-minute grace alone', function () {
    $this->freezeSecond();
    $cashIn = PF::pendingCashIn(PF::tierOne(), 500, ['expires_at' => now()->subMinutes(9)]);
    $future = PF::pendingCashIn(PF::tierOne(), 500, ['expires_at' => now()->addMinutes(30)]);

    expireCashIns();

    expect($cashIn->fresh()->status)->toBe(CashInStatus::Pending)
        ->and($future->fresh()->status)->toBe(CashInStatus::Pending);
});

it('never touches a paid or failed cash-in past its expiry (:dataset)', function (CashInStatus $status) {
    $cashIn = PF::pendingCashIn(PF::tierOne(), 500, ['status' => $status, 'expires_at' => now()->subHour(), 'paid_at' => $status === CashInStatus::Paid ? now()->subMinutes(70) : null]);
    $before = $cashIn->fresh()->only(['status', 'paid_at', 'failure_reason', 'updated_at']);

    expireCashIns();

    expect($cashIn->fresh()->only(['status', 'paid_at', 'failure_reason', 'updated_at']))->toEqual($before);
})->with([CashInStatus::Paid, CashInStatus::Failed]);

it('changes nothing on a second run', function () {
    $this->freezeSecond();
    $cashIn = PF::pendingCashIn(PF::tierOne(), 500, ['expires_at' => now()->subHour()]);
    expireCashIns();
    $after = DB::table('cash_ins')->where('id', $cashIn->id)->first();

    $this->travel(5)->minutes();
    expireCashIns();

    expect(DB::table('cash_ins')->where('id', $cashIn->id)->first())->toEqual($after);
});

it('moves no money and writes no ledger row', function () {
    $user = PF::tierOne(300);
    PF::pendingCashIn($user, 500, ['expires_at' => now()->subHour()]);
    $before = WF::state();

    expireCashIns();

    expect(WF::state())->toBe($before);
});

it('expires each user\'s stale checkouts in one run', function () {
    $stale = collect(range(1, 4))->map(fn () => PF::pendingCashIn(PF::tierOne(), 100, ['expires_at' => now()->subHour()]));

    expireCashIns();

    expect($stale->map(fn ($c) => $c->fresh()->status)->unique()->all())->toBe([CashInStatus::Expired]);
});

it('takes no lock on wallets', function () {
    PF::pendingCashIn(PF::tierOne(), 500, ['expires_at' => now()->subHour()]);
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = $query->sql;
        }
    });

    expireCashIns();

    expect(array_filter($locks, fn (string $sql) => str_contains($sql, '`wallets`')))->toBe([]);
});

it('schedules :dataset every five minutes, without overlapping, on one server', function (string $job) {
    $event = paymentsScheduled($job);

    expect($event)->not->toBeNull("{$job} is not scheduled")
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
})->with([ExpireCashIns::class, ReprocessPaymentWebhooks::class]);

it('schedules RefundFailedPayouts hourly, without overlapping, on one server', function () {
    $event = paymentsScheduled(RefundFailedPayouts::class);

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});
