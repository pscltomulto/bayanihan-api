<?php

use App\Exceptions\Domain\IdempotencyConflict;
use App\Exceptions\Domain\InsufficientPoints;
use App\Exceptions\Domain\InvalidWalletOperation;
use App\Models\LedgerEntry;
use App\Models\Task;
use App\Services\LedgerGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\WalletFixtures as W;

/*
| WalletService escrow legs for a ₱200 task with a ₱10 fee (plan §2):
| lockForTask, releaseToWorker, refundPoster. Rows are asserted in insertion
| order, in the order the plan's table lists the legs.
*/

beforeEach(fn () => W::boot());

// ---------------------------------------------------------------------------
// lockForTask
// ---------------------------------------------------------------------------

it('locks the task points from the poster available into locked', function () {
    $poster = W::user();
    W::fund($poster, 500);
    $task = W::task($poster, 200);

    $group = W::service()->lockForTask($task);

    expect($group)->toBeInstanceOf(LedgerGroup::class)
        ->and($group->replayed)->toBeFalse()
        ->and(W::legs($group))->toBe([
            ['escrow_lock', $poster->id, 'available', -200, 300],
            ['escrow_lock', $poster->id, 'locked', 200, 200],
        ])
        ->and(W::wallet($poster)->available)->toBe(300)
        ->and(W::wallet($poster)->locked)->toBe(200);
});

it('links every lock row to the task and stores the legs as lock:task:{id}:{n}', function () {
    $poster = W::user();
    W::fund($poster, 200);
    $task = W::task($poster, 200);

    $group = W::service()->lockForTask($task);

    expect(LedgerEntry::query()->where('group_ulid', $group->groupUlid)->pluck('task_id')->unique()->all())->toBe([$task->id])
        ->and(W::keys($group))->toBe(["lock:task:{$task->id}:1", "lock:task:{$task->id}:2"]);
});

it('returns the written rows in the LedgerGroup entries', function () {
    $poster = W::user();
    W::fund($poster, 200);
    $task = W::task($poster, 200);

    $group = W::service()->lockForTask($task);

    expect($group->entries)->toHaveCount(2)
        ->and($group->entries->every(fn ($e) => $e instanceof LedgerEntry && $e->group_ulid === $group->groupUlid))->toBeTrue()
        ->and(strlen($group->groupUlid))->toBe(26);
});

it('bumps the poster wallet version exactly once on lock', function () {
    $poster = W::user();
    W::fund($poster, 200);
    $before = W::wallet($poster)->version;
    $task = W::task($poster, 200);

    W::service()->lockForTask($task);

    expect(W::wallet($poster)->version)->toBe($before + 1);
});

it('sums the lock group to zero', function () {
    $poster = W::user();
    W::fund($poster, 200);
    $task = W::task($poster, 200);

    expect(W::groupSum(W::service()->lockForTask($task)))->toBe(0);
});

it('throws InsufficientPoints and writes nothing when the poster cannot cover the lock', function () {
    $poster = W::user();
    W::fund($poster, 199);
    $task = W::task($poster, 200);
    $before = W::state();

    expect(fn () => W::service()->lockForTask($task))->toThrow(InsufficientPoints::class)
        ->and(W::state())->toBe($before);
});

// ---------------------------------------------------------------------------
// releaseToWorker
// ---------------------------------------------------------------------------

it('releases escrow: poster locked -200, worker available +190, platform available +10', function () {
    $task = W::lockedTask(200);
    $platform = W::platform();

    $group = W::service()->releaseToWorker($task);

    expect(W::legs($group))->toBe([
        ['escrow_release', $task->poster_id, 'locked', -200, 0],
        ['task_payout', $task->worker_id, 'available', 190, 190],
        ['platform_fee', $platform->id, 'available', 10, 10],
    ])
        ->and(W::wallet($task->poster_id)->locked)->toBe(0)
        ->and(W::wallet($task->worker_id)->available)->toBe(190)
        ->and(W::wallet($platform)->available)->toBe(10);
});

it('uses tasks.fee fixed at posting, not a fee recomputed from the current setting', function () {
    $poster = W::user();
    W::fund($poster, 200);
    $task = W::task($poster, 200, W::user(), fee: 17);
    W::service()->lockForTask($task);

    $group = W::service()->releaseToWorker($task->fresh());

    expect(W::legs($group)[1][3])->toBe(183)
        ->and(W::legs($group)[2][3])->toBe(17);
});

it('adds the payout to the worker lifetime_earned', function () {
    $task = W::lockedTask(200);

    W::service()->releaseToWorker($task);

    expect(W::wallet($task->worker_id)->lifetime_earned)->toBe(190)
        ->and(W::wallet($task->poster_id)->lifetime_earned)->toBe(0);
});

it('links every release row to the task', function () {
    $task = W::lockedTask(200);

    $group = W::service()->releaseToWorker($task);

    expect(LedgerEntry::query()->where('group_ulid', $group->groupUlid)->pluck('task_id')->unique()->all())->toBe([$task->id])
        ->and(W::keys($group))->toBe(["settle:task:{$task->id}:1", "settle:task:{$task->id}:2", "settle:task:{$task->id}:3"]);
});

it('bumps poster, worker and platform versions exactly once each on release', function () {
    $task = W::lockedTask(200);
    $platform = W::platform();
    $before = W::snapshot();

    W::service()->releaseToWorker($task);
    $after = W::snapshot();

    expect($after[$task->poster_id]['version'])->toBe($before[$task->poster_id]['version'] + 1)
        ->and($after[$task->worker_id]['version'])->toBe($before[$task->worker_id]['version'] + 1)
        ->and($after[$platform->id]['version'])->toBe($before[$platform->id]['version'] + 1);
});

it('sums the release group to zero', function () {
    $task = W::lockedTask(200);

    expect(W::groupSum(W::service()->releaseToWorker($task)))->toBe(0);
});

it('throws InvalidWalletOperation and writes nothing when releasing a task without a worker', function () {
    $task = W::lockedTask(200, withWorker: false);
    $before = W::state();

    expect(fn () => W::service()->releaseToWorker($task))->toThrow(InvalidWalletOperation::class)
        ->and(W::state())->toBe($before);
});

it('throws InvalidWalletOperation and writes nothing when the task has no escrow', function () {
    $poster = W::user();
    $task = W::task($poster, 200, W::user());
    $before = W::state();

    expect(fn () => W::service()->releaseToWorker($task))->toThrow(InvalidWalletOperation::class, 'no matching escrow')
        ->and(W::state())->toBe($before);
});

// ---------------------------------------------------------------------------
// refundPoster
// ---------------------------------------------------------------------------

it('refunds escrow: poster locked -200, poster available +200', function () {
    $task = W::lockedTask(200);

    $group = W::service()->refundPoster($task);

    expect(W::legs($group))->toBe([
        ['refund', $task->poster_id, 'locked', -200, 0],
        ['refund', $task->poster_id, 'available', 200, 200],
    ])
        ->and(W::wallet($task->poster_id)->available)->toBe(200)
        ->and(W::wallet($task->poster_id)->locked)->toBe(0);
});

it('links refund rows to the task, sums to zero and bumps the poster version once', function () {
    $task = W::lockedTask(200);
    $before = W::wallet($task->poster_id)->version;

    $group = W::service()->refundPoster($task);

    expect(LedgerEntry::query()->where('group_ulid', $group->groupUlid)->pluck('task_id')->unique()->all())->toBe([$task->id])
        ->and(W::groupSum($group))->toBe(0)
        ->and(W::wallet($task->poster_id)->version)->toBe($before + 1);
});

it('refunds without needing a worker', function () {
    $task = W::lockedTask(200, withWorker: false);

    expect(W::service()->refundPoster($task)->replayed)->toBeFalse();
});

it('throws InvalidWalletOperation and writes nothing when refunding a task that was never locked', function () {
    $poster = W::user();
    W::fund($poster, 500);
    $task = W::task($poster, 200);
    $before = W::state();

    expect(fn () => W::service()->refundPoster($task))->toThrow(InvalidWalletOperation::class, 'no matching escrow')
        ->and(W::state())->toBe($before);
});

// ---------------------------------------------------------------------------
// Per-task escrow (decision 0002 addendum)
// ---------------------------------------------------------------------------

it('never settles a task from another task\'s escrow', function () {
    $poster = W::user();
    W::fund($poster, 400);
    $locked = W::task($poster, 200, W::user());
    W::service()->lockForTask($locked);
    $unlocked = W::task($poster, 200, W::user());
    $before = W::state();

    expect(fn () => W::service()->releaseToWorker($unlocked))->toThrow(InvalidWalletOperation::class, 'no matching escrow')
        ->and(fn () => W::service()->refundPoster($unlocked))->toThrow(InvalidWalletOperation::class, 'no matching escrow')
        ->and(W::state())->toBe($before);
});

it('replays a repeated settlement and refuses a different settlement of the same task', function () {
    $task = W::lockedTask(200, extraFunds: 400);
    $first = W::service()->releaseToWorker($task);
    $before = W::state();

    expect(W::service()->releaseToWorker($task)->groupUlid)->toBe($first->groupUlid)
        ->and(fn () => W::service()->refundPoster($task))->toThrow(IdempotencyConflict::class)
        ->and(fn () => W::service()->splitDispute(W::dispute($task), 100))->toThrow(IdempotencyConflict::class)
        ->and(W::state())->toBe($before);
});

it('replays a repeated lock, also after the task was settled', function () {
    $task = W::lockedTask(200);
    W::service()->refundPoster($task);
    $before = W::state();

    expect(W::service()->lockForTask($task)->replayed)->toBeTrue()
        ->and(W::state())->toBe($before);
});

it('uses the task values in the database, not the instance passed in', function () {
    $task = W::lockedTask(200);
    $task->points = 150;
    $task->fee = 0;
    $task->worker_id = W::user()->id;

    $group = W::service()->releaseToWorker($task);

    expect(W::legs($group)[0][3])->toBe(-200)
        ->and(W::legs($group)[1][1])->toBe($task->getOriginal('worker_id'))
        ->and(W::legs($group)[2][3])->toBe(10);
});

it('throws InvalidWalletOperation when a lock finds the task already holding escrow', function () {
    $poster = W::user();
    W::fund($poster, 500);
    $task = W::task($poster, 200);
    // Simulate escrow written without the lock key (a bug or tampering).
    $group = (string) Str::ulid();
    foreach ([['available', -200, 300], ['locked', 200, 200]] as $n => [$bucket, $amount, $after]) {
        DB::table('ledger_entries')->insert([
            'group_ulid' => $group, 'wallet_user_id' => $poster->id, 'type' => 'escrow_lock', 'bucket' => $bucket,
            'amount' => $amount, 'balance_after' => $after, 'task_id' => $task->id, 'idempotency_key' => "forged:{$task->id}:{$n}",
            'created_at' => now(),
        ]);
    }

    expect(fn () => W::service()->lockForTask($task))->toThrow(InvalidWalletOperation::class, 'already has escrow');
});

it('throws InvalidWalletOperation for task points or fee that cannot be escrowed', function (int $points, int $fee) {
    $poster = W::user();
    W::fund($poster, 500);
    $task = W::task($poster, $points, W::user(), fee: $fee);
    $before = W::state();

    expect(fn () => W::service()->lockForTask($task))->toThrow(InvalidWalletOperation::class)
        ->and(W::state())->toBe($before);
})->with(['zero points' => [0, 0], 'fee above points' => [100, 101]]);

it('throws InvalidWalletOperation when the poster is also the worker', function () {
    $poster = W::user();
    W::fund($poster, 500);
    $task = W::task($poster, 200, $poster);

    expect(fn () => W::service()->lockForTask($task))->toThrow(InvalidWalletOperation::class)
        ->and(fn () => W::service()->releaseToWorker($task))->toThrow(InvalidWalletOperation::class);
});

it('throws InvalidWalletOperation when the platform user is the poster or the worker', function () {
    $platform = W::platform();
    $poster = W::user();
    W::fund($poster, 500);

    expect(fn () => W::service()->lockForTask(W::task($poster, 200, $platform)))->toThrow(InvalidWalletOperation::class)
        ->and(fn () => W::service()->lockForTask(Task::factory()->create(['poster_id' => $platform->id, 'worker_id' => $poster->id, 'points' => 200, 'fee' => 10])))->toThrow(InvalidWalletOperation::class);
});

it('throws a LogicException (500, not 404) when the platform wallet is missing', function () {
    $task = W::lockedTask(200);
    config(['bayanihan.platform_user_phone' => '+639999999999']);
    app()->forgetScopedInstances();

    expect(fn () => W::service()->releaseToWorker($task))->toThrow(LogicException::class, 'platform wallet is missing');

    Route::middleware('api')->post('api/v1/_test/wallet-release', fn () => W::service()->releaseToWorker($task));
    assertErrorShape($this->postJson('api/v1/_test/wallet-release'), 500, 'SERVER_ERROR');
});
