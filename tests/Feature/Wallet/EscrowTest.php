<?php

use App\Exceptions\Domain\InsufficientPoints;
use App\Exceptions\Domain\InvalidWalletOperation;
use App\Models\LedgerEntry;
use App\Services\LedgerGroup;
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

    $group = W::service()->lockForTask($task, "lock:task:{$task->id}");

    expect($group)->toBeInstanceOf(LedgerGroup::class)
        ->and($group->replayed)->toBeFalse()
        ->and(W::legs($group))->toBe([
            ['escrow_lock', $poster->id, 'available', -200, 300],
            ['escrow_lock', $poster->id, 'locked', 200, 200],
        ])
        ->and(W::wallet($poster)->available)->toBe(300)
        ->and(W::wallet($poster)->locked)->toBe(200);
});

it('links every lock row to the task and stores the legs as {key}:{n}', function () {
    $poster = W::user();
    W::fund($poster, 200);
    $task = W::task($poster, 200);

    $group = W::service()->lockForTask($task, 'lock:task:x');

    expect(LedgerEntry::query()->where('group_ulid', $group->groupUlid)->pluck('task_id')->unique()->all())->toBe([$task->id])
        ->and(W::keys($group))->toBe(['lock:task:x:1', 'lock:task:x:2']);
});

it('returns the written rows in the LedgerGroup entries', function () {
    $poster = W::user();
    W::fund($poster, 200);
    $task = W::task($poster, 200);

    $group = W::service()->lockForTask($task, 'lock:task:x');

    expect($group->entries)->toHaveCount(2)
        ->and($group->entries->every(fn ($e) => $e instanceof LedgerEntry && $e->group_ulid === $group->groupUlid))->toBeTrue()
        ->and(strlen($group->groupUlid))->toBe(26);
});

it('bumps the poster wallet version exactly once on lock', function () {
    $poster = W::user();
    W::fund($poster, 200);
    $before = W::wallet($poster)->version;
    $task = W::task($poster, 200);

    W::service()->lockForTask($task, 'lock:task:x');

    expect(W::wallet($poster)->version)->toBe($before + 1);
});

it('sums the lock group to zero', function () {
    $poster = W::user();
    W::fund($poster, 200);
    $task = W::task($poster, 200);

    expect(W::groupSum(W::service()->lockForTask($task, 'lock:task:x')))->toBe(0);
});

it('throws InsufficientPoints and writes nothing when the poster cannot cover the lock', function () {
    $poster = W::user();
    W::fund($poster, 199);
    $task = W::task($poster, 200);
    $before = W::state();

    expect(fn () => W::service()->lockForTask($task, 'lock:task:x'))->toThrow(InsufficientPoints::class)
        ->and(W::state())->toBe($before);
});

// ---------------------------------------------------------------------------
// releaseToWorker
// ---------------------------------------------------------------------------

it('releases escrow: poster locked -200, worker available +190, platform available +10', function () {
    $task = W::lockedTask(200);
    $platform = W::platform();

    $group = W::service()->releaseToWorker($task, "release:task:{$task->id}");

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
    W::service()->lockForTask($task, 'lock:task:x');

    $group = W::service()->releaseToWorker($task->fresh(), 'release:task:x');

    expect(W::legs($group)[1][3])->toBe(183)
        ->and(W::legs($group)[2][3])->toBe(17);
});

it('adds the payout to the worker lifetime_earned', function () {
    $task = W::lockedTask(200);

    W::service()->releaseToWorker($task, 'release:task:x');

    expect(W::wallet($task->worker_id)->lifetime_earned)->toBe(190)
        ->and(W::wallet($task->poster_id)->lifetime_earned)->toBe(0);
});

it('links every release row to the task', function () {
    $task = W::lockedTask(200);

    $group = W::service()->releaseToWorker($task, 'release:task:x');

    expect(LedgerEntry::query()->where('group_ulid', $group->groupUlid)->pluck('task_id')->unique()->all())->toBe([$task->id])
        ->and(W::keys($group))->toBe(['release:task:x:1', 'release:task:x:2', 'release:task:x:3']);
});

it('bumps poster, worker and platform versions exactly once each on release', function () {
    $task = W::lockedTask(200);
    $platform = W::platform();
    $before = W::snapshot();

    W::service()->releaseToWorker($task, 'release:task:x');
    $after = W::snapshot();

    expect($after[$task->poster_id]['version'])->toBe($before[$task->poster_id]['version'] + 1)
        ->and($after[$task->worker_id]['version'])->toBe($before[$task->worker_id]['version'] + 1)
        ->and($after[$platform->id]['version'])->toBe($before[$platform->id]['version'] + 1);
});

it('sums the release group to zero', function () {
    $task = W::lockedTask(200);

    expect(W::groupSum(W::service()->releaseToWorker($task, 'release:task:x')))->toBe(0);
});

it('throws InvalidWalletOperation and writes nothing when releasing a task without a worker', function () {
    $task = W::lockedTask(200, withWorker: false);
    $before = W::state();

    expect(fn () => W::service()->releaseToWorker($task, 'release:task:x'))->toThrow(InvalidWalletOperation::class)
        ->and(W::state())->toBe($before);
});

it('throws InsufficientPoints and writes nothing when the poster has nothing locked', function () {
    $poster = W::user();
    $task = W::task($poster, 200, W::user());
    $before = W::state();

    expect(fn () => W::service()->releaseToWorker($task, 'release:task:x'))->toThrow(InsufficientPoints::class)
        ->and(W::state())->toBe($before);
});

// ---------------------------------------------------------------------------
// refundPoster
// ---------------------------------------------------------------------------

it('refunds escrow: poster locked -200, poster available +200', function () {
    $task = W::lockedTask(200);

    $group = W::service()->refundPoster($task, "refund:task:{$task->id}");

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

    $group = W::service()->refundPoster($task, 'refund:task:x');

    expect(LedgerEntry::query()->where('group_ulid', $group->groupUlid)->pluck('task_id')->unique()->all())->toBe([$task->id])
        ->and(W::groupSum($group))->toBe(0)
        ->and(W::wallet($task->poster_id)->version)->toBe($before + 1);
});

it('refunds without needing a worker', function () {
    $task = W::lockedTask(200, withWorker: false);

    expect(W::service()->refundPoster($task, 'refund:task:x')->replayed)->toBeFalse();
});

it('throws InsufficientPoints and writes nothing when refunding a task that was never locked', function () {
    $poster = W::user();
    W::fund($poster, 500);
    $task = W::task($poster, 200);
    $before = W::state();

    expect(fn () => W::service()->refundPoster($task, 'refund:task:x'))->toThrow(InsufficientPoints::class)
        ->and(W::state())->toBe($before);
});
