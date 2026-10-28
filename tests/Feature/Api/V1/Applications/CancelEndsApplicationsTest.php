<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Application;
use App\Models\TaskReleasedWorker;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => A::boot());

it('marks every pending application expired, with decided_at, and zeroes the counters', function () {
    $task = A::lockedTask();
    $pairs = A::pendingApplicants($task, 3);
    $pairs[0][1]->forceFill(['shortlisted' => true])->save();
    A::recount($task);

    T::cancel($task->poster, $task)->assertOk();

    foreach ($pairs as [, $application]) {
        $fresh = $application->fresh();
        expect($fresh->status)->toBe(ApplicationStatus::Expired)
            ->and($fresh->decided_at)->not->toBeNull();
    }

    $fresh = $task->fresh();
    expect($fresh->status)->toBe(TaskStatus::Cancelled)
        ->and($fresh->applicant_count)->toBe(0)
        ->and($fresh->shortlist_count)->toBe(0);
    A::assertInvariants($task);
});

it('leaves withdrawn and released applications alone', function () {
    $task = A::lockedTask();
    $withdrawn = A::application($task, A::worker(), ['status' => ApplicationStatus::Withdrawn, 'decided_at' => now()->subHour()]);
    $releasedWorker = A::worker();
    $released = A::application($task, $releasedWorker, ['status' => ApplicationStatus::Released, 'decided_at' => now()->subHour()]);
    TaskReleasedWorker::factory()->create(['task_id' => $task->id, 'worker_id' => $releasedWorker->id]);
    A::application($task, A::worker());

    T::cancel($task->poster, $task)->assertOk();

    expect($withdrawn->fresh()->status)->toBe(ApplicationStatus::Withdrawn)
        ->and($released->fresh()->status)->toBe(ApplicationStatus::Released);
});

it('tells each expired applicant cancelled, once, and nobody else', function () {
    $task = A::lockedTask();
    $pairs = A::pendingApplicants($task, 3);
    $withdrawnWorker = A::worker();
    A::application($task, $withdrawnWorker, ['status' => ApplicationStatus::Withdrawn, 'decided_at' => now()]);

    T::cancel($task->poster, $task)->assertOk();

    foreach ($pairs as [$worker]) {
        $notices = A::notices($worker, 'cancelled');
        expect($notices)->toHaveCount(1)
            ->and($notices->sole()['data']['task_ulid'])->toBe($task->ulid)
            ->and(array_keys($notices->sole()['data']))->toEqualCanonicalizing(A::TASK_NOTICE_KEYS);
    }

    expect(A::noticeCount(null, 'cancelled'))->toBe(3)
        ->and(A::noticeCount($withdrawnWorker))->toBe(0)
        ->and(A::noticeCount($task->poster_id, 'cancelled'))->toBe(0);
});

it('writes nothing more and sends nothing more on a replayed cancel', function () {
    $task = A::lockedTask();
    A::pendingApplicants($task, 2);
    T::cancel($task->poster, $task)->assertOk();
    $notices = A::noticeCount();
    $state = W::state();

    T::cancel($task->poster, $task)->assertOk();

    expect(A::noticeCount())->toBe($notices)
        ->and(W::state())->toBe($state)
        ->and(Application::query()->where('status', ApplicationStatus::Expired)->count())->toBe(2);
});

it('expires the applications of a held task as well', function () {
    $task = A::lockedTask(attributes: ['moderation' => TaskModeration::Held]);
    [[, $application]] = A::pendingApplicants($task, 1);

    T::cancel($task->poster, $task)->assertOk();

    expect($application->fresh()->status)->toBe(ApplicationStatus::Expired);
});

it('still refunds the whole escrow in one balanced group and keeps ledger:check clean', function () {
    $task = A::lockedTask();
    A::pendingApplicants($task, 2);

    T::cancel($task->poster, $task)->assertOk();

    expect(T::ledgerLegs($task, 'refund'))->toBe([[$task->poster_id, 'locked', -300], [$task->poster_id, 'available', 300]])
        ->and(W::wallet($task->poster)->available)->toBe(1000)
        ->and(W::wallet($task->poster)->locked)->toBe(0);
    $this->artisan('ledger:check')->assertExitCode(0);
});

it('does not touch the applications of another task of the same poster', function () {
    $poster = T::poster(2000);
    $cancelled = A::lockedTask($poster);
    $kept = A::lockedTask($poster);
    [[, $keptApplication]] = A::pendingApplicants($kept, 1);
    A::pendingApplicants($cancelled, 1);

    T::cancel($poster, $cancelled)->assertOk();

    expect($keptApplication->fresh()->status)->toBe(ApplicationStatus::Pending)
        ->and($kept->fresh()->applicant_count)->toBe(1);
});

it('shows an expired application to its worker with its status', function () {
    $task = A::lockedTask();
    [[$worker, $application]] = A::pendingApplicants($task, 1);

    T::cancel($task->poster, $task)->assertOk();

    expect(A::show($worker, $application)->assertOk()->json('data.status'))->toBe('expired')
        ->and(A::ulids(A::mine($worker, ['status' => 'closed'])))->toBe([$application->ulid]);
});
