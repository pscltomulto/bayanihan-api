<?php

use App\Exceptions\Domain\InvalidWalletOperation;
use App\Models\LedgerEntry;
use Tests\Support\WalletFixtures as W;

/*
| splitDispute(Dispute, int $workerShare, string $key) on a ₱200 escrow.
| fee = FeeCalculator::splitFee(share) = min(share, max(intdiv(share*rate,100), min)).
| Zero-amount legs are omitted.
*/

beforeEach(fn () => W::boot());

it('splits share 120: poster locked -200, worker +110, platform +10, poster available +80', function () {
    $task = W::lockedTask(200);
    $dispute = W::dispute($task);
    $platform = W::platform();

    $group = W::service()->splitDispute($dispute, 120);

    expect(W::legs($group))->toBe([
        ['escrow_release', $task->poster_id, 'locked', -200, 0],
        ['task_payout', $task->worker_id, 'available', 110, 110],
        ['platform_fee', $platform->id, 'available', 10, 10],
        ['refund', $task->poster_id, 'available', 80, 80],
    ]);
});

it('links every split row to both the dispute and its task', function () {
    $task = W::lockedTask(200);
    $dispute = W::dispute($task);

    $group = W::service()->splitDispute($dispute, 120);
    $rows = LedgerEntry::query()->where('group_ulid', $group->groupUlid)->get();

    expect($rows->pluck('dispute_id')->unique()->all())->toBe([$dispute->id])
        ->and($rows->pluck('task_id')->unique()->all())->toBe([$task->id])
        ->and(W::keys($group))->toBe(["settle:task:{$task->id}:1", "settle:task:{$task->id}:2", "settle:task:{$task->id}:3", "settle:task:{$task->id}:4"]);
});

it('sums the split group to zero', function (int $share) {
    $task = W::lockedTask(200);

    expect(W::groupSum(W::service()->splitDispute(W::dispute($task), $share)))->toBe(0);
})->with([0, 8, 120, 199, 200]);

it('adds the split payout to the worker lifetime_earned', function () {
    $task = W::lockedTask(200);

    W::service()->splitDispute(W::dispute($task), 120);

    expect(W::wallet($task->worker_id)->lifetime_earned)->toBe(110);
});

it('bumps each touched wallet version exactly once (poster touched twice, bumped once)', function () {
    $task = W::lockedTask(200);
    $platform = W::platform();
    $before = W::snapshot();

    W::service()->splitDispute(W::dispute($task), 120);
    $after = W::snapshot();

    expect($after[$task->poster_id]['version'])->toBe($before[$task->poster_id]['version'] + 1)
        ->and($after[$task->worker_id]['version'])->toBe($before[$task->worker_id]['version'] + 1)
        ->and($after[$platform->id]['version'])->toBe($before[$platform->id]['version'] + 1);
});

it('writes no task_payout or platform_fee row for share 0 and leaves worker and platform untouched', function () {
    $task = W::lockedTask(200);
    $platform = W::platform();
    $before = W::snapshot();

    $group = W::service()->splitDispute(W::dispute($task), 0);
    $after = W::snapshot();

    expect(W::legs($group))->toBe([
        ['escrow_release', $task->poster_id, 'locked', -200, 0],
        ['refund', $task->poster_id, 'available', 200, 200],
    ])
        ->and($after[$task->worker_id])->toBe($before[$task->worker_id])
        ->and($after[$platform->id])->toBe($before[$platform->id])
        ->and(W::keys($group))->toBe(["settle:task:{$task->id}:1", "settle:task:{$task->id}:2"]);
});

it('caps the fee at the share: share 8 gives fee 8, no payout row, refund 192', function () {
    $task = W::lockedTask(200);
    $platform = W::platform();

    $group = W::service()->splitDispute(W::dispute($task), 8);

    expect(W::legs($group))->toBe([
        ['escrow_release', $task->poster_id, 'locked', -200, 0],
        ['platform_fee', $platform->id, 'available', 8, 8],
        ['refund', $task->poster_id, 'available', 192, 192],
    ])
        ->and(W::wallet($task->worker_id)->available)->toBe(0);
});

it('writes no refund row when the whole escrow goes to the worker', function () {
    $task = W::lockedTask(200);
    $platform = W::platform();

    $group = W::service()->splitDispute(W::dispute($task), 200);

    expect(W::legs($group))->toBe([
        ['escrow_release', $task->poster_id, 'locked', -200, 0],
        ['task_payout', $task->worker_id, 'available', 190, 190],
        ['platform_fee', $platform->id, 'available', 10, 10],
    ]);
});

it('throws InvalidWalletOperation and writes nothing for a share outside 0..points', function (int $share) {
    $task = W::lockedTask(200);
    $dispute = W::dispute($task);
    $before = W::state();

    expect(fn () => W::service()->splitDispute($dispute, $share))->toThrow(InvalidWalletOperation::class)
        ->and(W::state())->toBe($before);
})->with([-1, 201, 1000]);

it('throws InvalidWalletOperation when a positive share has no worker to pay', function () {
    $task = W::lockedTask(200, withWorker: false);
    $dispute = W::dispute($task);
    $before = W::state();

    expect(fn () => W::service()->splitDispute($dispute, 120))->toThrow(InvalidWalletOperation::class)
        ->and(W::state())->toBe($before);
});

it('throws InvalidWalletOperation when the dispute does not belong to the task', function () {
    $task = W::lockedTask(200);
    $other = W::lockedTask(200);
    $dispute = W::dispute($other);
    $dispute->task_id = $task->id;
    $before = W::state();

    expect(fn () => W::service()->splitDispute($dispute, 120))->toThrow(InvalidWalletOperation::class, 'does not belong')
        ->and(W::state())->toBe($before);
});

it('throws InvalidWalletOperation and writes nothing when splitting a task without escrow', function () {
    $poster = W::user();
    W::fund($poster, 500);
    W::lockedTask(200);
    $task = W::task($poster, 200, W::user());
    $before = W::state();

    expect(fn () => W::service()->splitDispute(W::dispute($task), 120))->toThrow(InvalidWalletOperation::class, 'no matching escrow')
        ->and(W::state())->toBe($before);
});
