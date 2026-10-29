<?php

use App\Enums\StandingReason;
use App\Models\Task;
use App\Services\LedgerAuditor;
use App\Services\StandingService;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TaskRace;

/*
| Standing is changed by one atomic UPDATE, so two changes racing from different
| transactions both land. The standing ops of task-op.php run StandingService in
| one transaction and keep the row lock for TaskRace::HOLD_MS, so the others
| queue on it. DatabaseTruncation leaves no wrapping transaction, so the
| "must be called inside a transaction" guard is testable here.
*/

beforeEach(fn () => A::boot());

/**
 * @param  list<array<string, mixed>>  $results
 * @return array<string, int>
 */
function standingOutcomes(array $results): array
{
    $counts = [];

    foreach ($results as $result) {
        $label = $result['ok'] ? (string) $result['status'] : (string) $result['code'];
        $counts[$label] = ($counts[$label] ?? 0) + 1;
    }

    ksort($counts);

    return $counts;
}

/**
 * @return list<int>
 */
function standingNoticeValues(int $userId): array
{
    return A::notices($userId, 'standing_lowered')->map(fn (array $notice) => $notice['data']['standing'])->sort()->values()->all();
}

it('refuses penalise and reward outside a transaction with a LogicException and changes nothing', function () {
    $user = A::worker();

    expect(fn () => app(StandingService::class)->penalise($user->id, StandingReason::WorkerDropout))->toThrow(LogicException::class)
        ->and(fn () => app(StandingService::class)->reward($user->id))->toThrow(LogicException::class)
        ->and(A::standing($user))->toBe(100)
        ->and(A::noticeCount())->toBe(0);
});

it('lands all 4 penalties raced on one user: 100 down to exactly 60, each notice with its own new value', function () {
    [$user, $results] = TaskRace::overlapping(function () {
        $user = A::worker();

        return [$user, array_map(fn () => ['standing-penalise', '-', (string) $user->id], range(1, 4))];
    }, fn () => $this->truncateTablesForAllConnections());

    expect(standingOutcomes($results))->toBe(['200' => 4])
        ->and(A::standing($user))->toBe(60)
        ->and(standingNoticeValues($user->id))->toBe([60, 70, 80, 90])
        ->and(collect($results)->pluck('value')->sort()->values()->all())->toBe([60, 70, 80, 90]);
})->repeat(2);

it('lands 2 rewards and 2 penalties raced on one user: 90 ends at 74 whatever the order', function () {
    [$user, $results] = TaskRace::overlapping(function () {
        $user = A::worker(standing: 90);

        return [$user, [
            ['standing-penalise', '-', (string) $user->id], ['standing-reward', '-', (string) $user->id],
            ['standing-penalise', '-', (string) $user->id], ['standing-reward', '-', (string) $user->id],
        ]];
    }, fn () => $this->truncateTablesForAllConnections());

    expect(standingOutcomes($results))->toBe(['200' => 4])
        ->and(A::standing($user))->toBe(74)
        ->and(A::noticeCount($user, 'standing_lowered'))->toBe(2);
})->repeat(2);

it('leaves every open task of the user in the band of the final standing after racing penalties', function () {
    [$user, $results] = TaskRace::overlapping(function () {
        $user = A::worker();
        A::task($user);
        A::task($user);

        return [$user, array_map(fn () => ['standing-penalise', '-', (string) $user->id], range(1, 4))];
    }, fn () => $this->truncateTablesForAllConnections());

    expect(standingOutcomes($results))->toBe(['200' => 4])
        ->and(A::standing($user))->toBe(60)
        ->and(Task::query()->where('poster_id', $user->id)->pluck('standing_band')->all())->toBe([1, 1]);
    A::assertStandingInvariants();
})->repeat(2);

it('lands both when a worker drops out of two tasks of two posters at once: 80, two dropouts, two notices', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $worker = A::worker();
        [$one] = A::assigned(T::poster(1000), $worker, [], 1);
        [$two] = A::assigned(T::poster(1000), $worker, [], 1);
        $token = AuthFixtures::token($worker);

        return [[$worker, $one, $two], [['withdraw-task', $token, $one->ulid], ['withdraw-task', $token, $two->ulid]]];
    }, fn () => $this->truncateTablesForAllConnections());

    [$worker, $one, $two] = $context;
    expect(standingOutcomes($results))->toBe(['200' => 2])
        ->and(A::standing($worker))->toBe(80)
        ->and(A::dropouts($worker))->toBe(2)
        ->and(standingNoticeValues($worker->id))->toBe([80, 90]);
    A::assertInvariants($one);
    A::assertInvariants($two);
    expect(app(LedgerAuditor::class)->check())->toBe([]);
})->repeat(2);

it('lands both when a poster cancels two tasks that both had applicants at once: 80, two notices', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $poster = T::poster(2000);
        $one = A::lockedTask($poster);
        $two = A::lockedTask($poster);
        // Past the owner's one-hour cancel grace (2026-10-29).
        A::pendingApplicants($one, 1, ['created_at' => now()->subHours(2)]);
        A::pendingApplicants($two, 1, ['created_at' => now()->subHours(2)]);
        $token = AuthFixtures::token($poster);

        return [[$poster, $one, $two], [['cancel', $token, $one->ulid], ['cancel', $token, $two->ulid]]];
    }, fn () => $this->truncateTablesForAllConnections());

    [$poster, $one, $two] = $context;
    expect(standingOutcomes($results))->toBe(['200' => 2])
        ->and(A::standing($poster))->toBe(80)
        ->and(standingNoticeValues($poster->id))->toBe([80, 90]);
    A::assertInvariants($one);
    A::assertInvariants($two);
    expect(app(LedgerAuditor::class)->check())->toBe([]);
})->repeat(2);

it('lands both without a deadlock when a worker drops out of a task while cancelling a task of their own that had applicants', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $user = A::worker();
        [$assigned] = A::assigned(T::poster(1000), $user, [], 1);
        $own = A::lockedTask($user, 300);
        A::pendingApplicants($own, 2, ['created_at' => now()->subHours(2)]);
        $remaining = A::lockedTask($user, 300);
        $token = AuthFixtures::token($user);

        return [[$user, $assigned, $own, $remaining], [['withdraw-task', $token, $assigned->ulid], ['cancel', $token, $own->ulid]]];
    }, fn () => $this->truncateTablesForAllConnections());

    [$user, $assigned, $own, $remaining] = $context;
    expect(standingOutcomes($results))->toBe(['200' => 2])
        ->and(A::standing($user))->toBe(80)
        ->and(standingNoticeValues($user->id))->toBe([80, 90])
        ->and($remaining->fresh()->standing_band)->toBe(2);
    A::assertInvariants($assigned);
    A::assertInvariants($own);
    A::assertInvariants($remaining);
    expect(app(LedgerAuditor::class)->check())->toBe([]);
})->repeat(3);
