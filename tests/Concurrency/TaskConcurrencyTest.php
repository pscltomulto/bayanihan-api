<?php

use App\Enums\TaskStatus;
use App\Models\LedgerEntry;
use App\Models\Task;
use App\Models\TaskLocation;
use App\Services\LedgerAuditor;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TaskRace;
use Tests\Support\WalletFixtures as W;

/*
| Separate PHP processes, each with its own DB connection, post and cancel
| through the real HTTP kernel at the same moment (tests/Support/task-op.php).
| DatabaseTruncation (tests/Pest.php) so the children see committed rows.
| Overlap is proven, not assumed: every process must have sent its first
| locking query before the first one released its lock.
*/

beforeEach(fn () => T::bootApi('tasks.store', 'tasks.cancel'));

/**
 * @param  list<string>  $keys  one Idempotency-Key per racer
 * @return list<list<string>>
 */
function postOps(string $token, array $keys, int $points = 300): array
{
    $body = base64_encode(json_encode(T::payload(['points' => $points, 'deadline_at' => T::deadline(2)])));

    return array_map(fn (string $key) => ['post', $token, $body, $key], $keys);
}

/**
 * @param  list<array<string, mixed>>  $results
 * @return array<string, int>
 */
function outcomes(array $results): array
{
    $counts = [];
    foreach ($results as $result) {
        $label = $result['ok'] ? (string) $result['status'] : (string) $result['code'];
        $counts[$label] = ($counts[$label] ?? 0) + 1;
    }
    ksort($counts);

    return $counts;
}

it('lets exactly 3 of 8 parallel 300-point posts through when the balance covers 3', function () {
    [$poster, $results] = TaskRace::overlapping(function () {
        $poster = T::poster(1000);
        $token = AuthFixtures::token($poster);

        return [$poster, postOps($token, array_map(fn (int $i) => "parallel-key-{$i}", range(1, 8)))];
    }, fn () => $this->truncateTablesForAllConnections());

    $wallet = W::wallet($poster);
    expect(outcomes($results))->toBe(['201' => 3, 'INSUFFICIENT_POINTS' => 5])
        ->and(Task::query()->count())->toBe(3)
        ->and(TaskLocation::query()->count())->toBe(3)
        ->and(LedgerEntry::query()->where('type', 'escrow_lock')->distinct()->count('group_ulid'))->toBe(3)
        ->and(LedgerEntry::query()->where('type', 'escrow_lock')->count())->toBe(6)
        ->and($wallet->available)->toBe(100)
        ->and($wallet->locked)->toBe(900)
        ->and(app(LedgerAuditor::class)->check())->toBe([]);
})->repeat(2);

it('lets exactly 5 of 8 parallel posts through when the open task limit is 5 and the balance is ample', function () {
    [$poster, $results] = TaskRace::overlapping(function () {
        $poster = T::poster(10000);
        $token = AuthFixtures::token($poster);

        return [$poster, postOps($token, array_map(fn (int $i) => "limit-key-{$i}", range(1, 8)))];
    }, fn () => $this->truncateTablesForAllConnections());

    $wallet = W::wallet($poster);
    expect(outcomes($results))->toBe(['201' => 5, 'LIMIT_REACHED' => 3])
        ->and(Task::query()->where('poster_id', $poster->id)->where('status', TaskStatus::Open)->count())->toBe(5)
        ->and($wallet->available)->toBe(8500)
        ->and($wallet->locked)->toBe(1500)
        ->and(app(LedgerAuditor::class)->check())->toBe([]);
})->repeat(2);

it('creates one task and one lock group when 8 processes post with the same Idempotency-Key', function () {
    [$poster, $results] = TaskRace::overlapping(function () {
        $poster = T::poster(1000);
        $token = AuthFixtures::token($poster);

        return [$poster, postOps($token, array_fill(0, 8, 'one-key-for-all'))];
    }, fn () => $this->truncateTablesForAllConnections());

    $ulids = array_values(array_unique(array_column($results, 'ulid')));
    $wallet = W::wallet($poster);
    expect(outcomes($results))->toBe(['200' => 7, '201' => 1])
        ->and($ulids)->toHaveCount(1)
        ->and(Task::query()->count())->toBe(1)
        ->and(LedgerEntry::query()->where('type', 'escrow_lock')->distinct()->count('group_ulid'))->toBe(1)
        ->and($wallet->available)->toBe(700)
        ->and($wallet->locked)->toBe(300)
        ->and(app(LedgerAuditor::class)->check())->toBe([]);
})->repeat(2);

it('refunds once and bumps the version once when 2 processes cancel the same task', function () {
    [$task, $results] = TaskRace::overlapping(function () {
        $task = T::lockedTask(points: 300);
        $token = AuthFixtures::token($task->poster);

        return [$task, [['cancel', $token, $task->ulid], ['cancel', $token, $task->ulid]]];
    }, fn () => $this->truncateTablesForAllConnections());

    $fresh = $task->fresh();
    expect(outcomes($results))->toBe(['200' => 2])
        ->and($fresh->status)->toBe(TaskStatus::Cancelled)
        ->and($fresh->version)->toBe($task->version + 1)
        ->and(LedgerEntry::query()->where('task_id', $task->id)->where('type', 'refund')->distinct()->count('group_ulid'))->toBe(1)
        ->and(LedgerEntry::query()->where('task_id', $task->id)->where('type', 'refund')->count())->toBe(2)
        ->and(W::wallet($task->poster_id)->available)->toBe(1000)
        ->and(W::wallet($task->poster_id)->locked)->toBe(0)
        ->and(app(LedgerAuditor::class)->check())->toBe([]);
})->repeat(2);

it('starts each concurrency test from truncated tables on the testing database', function () {
    expect(Task::query()->count())->toBe(0);
});
