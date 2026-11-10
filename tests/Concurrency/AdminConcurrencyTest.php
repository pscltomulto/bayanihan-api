<?php

use App\Enums\AdminAction;
use App\Enums\ApplicationStatus;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\Application;
use App\Models\User;
use App\Models\Verification;
use App\Services\Admin\AdminLogger;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TaskRace;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 10: the 8a races. Admin racers call the console services in
| their own process (task-op.php admin-*); app racers send real API
| requests. TaskRace::overlapping proves they overlapped. Every race ends
| with a balanced ledger, one settle group at most and exactly one admin
| log per change that happened.
|
| Also here, where no test transaction wraps the call: AdminLogger refuses
| to write outside a transaction.
*/

beforeEach(fn () => R::boot('disputes.statement', 'reports.store'));

function adminOutcomes(array $results): array
{
    $counts = [];

    foreach ($results as $result) {
        $label = $result['ok'] ? 'ok' : (string) $result['code'];
        $counts[$label] = ($counts[$label] ?? 0) + 1;
    }

    ksort($counts);

    return $counts;
}

function adminBody(array $body): string
{
    return base64_encode((string) json_encode($body));
}

function adminReset(): Closure
{
    return fn () => test()->truncateTablesForAllConnections();
}

function raceDispute(string $status = 'open'): array
{
    [$poster, $worker] = R::pair();
    $task = W::proofSubmitted($poster, $worker);
    $dispute = R::disputeRow($task, ['status' => $status, 'response_due_at' => now()->subMinute()] + ($status === 'open' ? ['statement_worker' => 'Tapos na po.'] : []));

    return [$task->fresh(), $dispute, $poster, $worker];
}

function nonViewLogs(?string $action = null): int
{
    $query = DB::table('admin_logs')->where('action', '!=', 'sensitive_view');

    return ($action === null ? $query : $query->where('action', $action))->count();
}

it('refuses to write an admin log outside a transaction', function () {
    $staff = AF::staff('admin');
    $user = User::factory()->create();

    expect(fn () => app(AdminLogger::class)->write($staff, AdminAction::UserWarn, $user, 'Rude messages'))->toThrow(LogicException::class);
    expect(DB::table('admin_logs')->count())->toBe(0);
});

it('lets one of two staff members rule a dispute; the other gets DISPUTE_RESOLVED', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$task, $dispute] = raceDispute();
        $body = adminBody(['outcome' => 'release_worker', 'note' => 'Natapos ang trabaho ayon sa mga larawan.']);

        return [$task, [
            ['admin-resolve', (string) AF::staff('admin')->id, (string) $dispute->id, $body],
            ['admin-resolve', (string) AF::staff('owner')->id, (string) $dispute->id, $body],
        ]];
    }, adminReset());

    expect(adminOutcomes($results))->toBe(['DISPUTE_RESOLVED' => 1, 'ok' => 1])
        ->and(W::settleGroups($context))->toBe(1)
        ->and(nonViewLogs('dispute_resolve'))->toBe(1)
        ->and($context->fresh()->status)->toBe(TaskStatus::Completed);
    R::assertTaskTrustInvariants($context);
    W::assertLedgerClean();
})->repeat(3);

it('answers a double click of the same ruling twice as done, paying once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$task, $dispute] = raceDispute();
        $staff = (string) AF::staff('admin')->id;
        $body = adminBody(['outcome' => 'split', 'worker_share' => 100, 'note' => 'Kalahati lang ang natapos sa trabaho.']);

        return [$task, [['admin-resolve', $staff, (string) $dispute->id, $body], ['admin-resolve', $staff, (string) $dispute->id, $body]]];
    }, adminReset());

    expect(adminOutcomes($results))->toBe(['ok' => 2])
        ->and(W::settleGroups($context))->toBe(1)
        ->and(nonViewLogs('dispute_resolve'))->toBe(1);
    W::assertLedgerClean();
})->repeat(3);

it('takes the worker\'s late statement before a ruling or refuses it with DISPUTE_RESOLVED after', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$task, $dispute, , $worker] = raceDispute('awaiting_response');

        return [[$task, $dispute], [
            ['admin-resolve', (string) AF::staff('admin')->id, (string) $dispute->id, adminBody(['outcome' => 'refund_poster', 'note' => 'Walang sagot ang worker sa takdang oras.'])],
            ['statement', AuthFixtures::token($worker), $dispute->ulid, adminBody(['statement' => 'Natapos ko po ang lahat ng hiniling.'])],
        ]];
    }, adminReset());

    [$task, $dispute] = $context;
    expect($results[0]['ok'])->toBeTrue()
        ->and($dispute->fresh()->status->value)->toBe('resolved')
        ->and(W::settleGroups($task))->toBe(1)
        ->and(nonViewLogs())->toBe(1);

    if ($results[1]['ok']) {
        expect($dispute->fresh()->statement_worker)->toBe('Natapos ko po ang lahat ng hiniling.');
    } else {
        expect($results[1]['code'])->toBe('DISPUTE_RESOLVED')
            ->and($dispute->fresh()->statement_worker)->toBeNull();
    }

    W::assertLedgerClean();
})->repeat(3);

it('ends hidden with one cause when staff hide a task as the third report arrives', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = T::task(T::poster(0));
        foreach (range(1, 2) as $i) {
            R::reportRow(T::poster(0, 2), 'task', $task->id, $task->poster_id);
        }
        DB::table('tasks')->where('id', $task->id)->update(['report_count' => 2]);

        return [$task, [
            ['admin-hide', (string) AF::staff('moderator')->id, (string) $task->id],
            ['report', AuthFixtures::token(T::poster(0, 2)), adminBody(['type' => 'task', 'target' => $task->ulid, 'reason' => 'scam'])],
        ]];
    }, adminReset());

    expect($context->fresh()->moderation)->toBe(TaskModeration::Hidden);

    if ($results[0]['ok']) {
        expect(nonViewLogs('task_hide'))->toBe(1)
            ->and($results[1]['status'])->toBeIn([201, 422]);
    } else {
        expect($results[0]['code'])->toBe('TASK_NOT_MODERATABLE')
            ->and($results[1]['status'])->toBe(201)
            ->and(nonViewLogs())->toBe(0);
    }
})->repeat(3);

it('keeps a restored task visible when a new report arrives during the restore', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = T::task(T::poster(0));
        foreach (range(1, 3) as $i) {
            R::reportRow(T::poster(0, 2), 'task', $task->id, $task->poster_id);
        }
        DB::table('tasks')->where('id', $task->id)->update(['report_count' => 3, 'moderation' => 'hidden']);

        return [$task, [
            ['admin-restore', (string) AF::staff('admin')->id, (string) $task->id],
            ['report', AuthFixtures::token(T::poster(0, 2)), adminBody(['type' => 'task', 'target' => $task->ulid, 'reason' => 'scam'])],
        ]];
    }, adminReset());

    expect($results[0]['ok'])->toBeTrue()
        ->and($context->fresh()->moderation)->toBe(TaskModeration::Clean)
        ->and(DB::table('reports')->where('reportable_id', $context->id)->where('status', 'open')->count())->toBeLessThanOrEqual(1)
        ->and(nonViewLogs('task_restore'))->toBe(1);
})->repeat(3);

it('approves an ID once when two staff members approve it together', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $verification = Verification::factory()->for(User::factory()->tier1())->create();

        return [$verification, [
            ['admin-approve-verification', (string) AF::staff('admin')->id, (string) $verification->id],
            ['admin-approve-verification', (string) AF::staff('moderator')->id, (string) $verification->id],
        ]];
    }, adminReset());

    expect(adminOutcomes($results))->toBe(['VERIFICATION_NOT_PENDING' => 1, 'ok' => 1])
        ->and($context->fresh()->status->value)->toBe('approved')
        ->and(nonViewLogs('verify_approve'))->toBe(1)
        ->and(A::noticeCount($context->user_id, 'verification_result'))->toBe(1);
})->repeat(3);

it('leaves no pending application of a suspended worker when an apply races the suspension', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = A::task(T::poster(0));
        $worker = A::worker();

        return [[$task, $worker], [
            ['admin-suspend', (string) AF::staff('admin')->id, (string) $worker->id],
            ['apply', AuthFixtures::token($worker), $task->ulid, adminBody(A::applyBody())],
        ]];
    }, adminReset());

    [$task, $worker] = $context;
    expect($results[0]['ok'])->toBeTrue()
        ->and($worker->fresh()->status)->toBe(UserStatus::Suspended)
        ->and($results[1]['ok'] ? $results[1]['status'] : $results[1]['code'])->toBeIn([201, 'ACCOUNT_SUSPENDED'])
        ->and(Application::query()->where('worker_id', $worker->id)->where('status', ApplicationStatus::Pending)->count())->toBe(0)
        ->and(nonViewLogs('user_suspend'))->toBe(1);

    if ($results[1]['ok']) {
        expect(Application::query()->where('worker_id', $worker->id)->value('status'))->toBe(ApplicationStatus::Withdrawn);
    } else {
        expect(Application::query()->where('worker_id', $worker->id)->count())->toBe(0)
            ->and($task->fresh()->applicant_count)->toBe(0);
    }
})->repeat(3);

it('leaves no pending application of a suspended applicant when a reopen races the suspension', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $poster = T::poster(1000);
        $worker = A::worker();
        [$task] = A::assigned($poster, $worker, [], 1);
        $applicant = User::query()->findOrFail(Application::query()->where('task_id', $task->id)->where('status', ApplicationStatus::NotSelected)->value('worker_id'));

        return [[$task, $applicant], [
            ['admin-suspend', (string) AF::staff('admin')->id, (string) $applicant->id],
            ['withdraw-task', AuthFixtures::token($worker), $task->ulid],
        ]];
    }, adminReset());

    [$task, $applicant] = $context;
    expect($results[0]['ok'])->toBeTrue()
        ->and($results[1]['ok'] ? $results[1]['status'] : $results[1]['code'])->toBe(200)
        ->and($applicant->fresh()->status)->toBe(UserStatus::Suspended)
        ->and($task->fresh()->status)->toBe(TaskStatus::Open)
        ->and(Application::query()->where('worker_id', $applicant->id)->where('status', ApplicationStatus::Pending)->count())->toBe(0)
        ->and(nonViewLogs('user_suspend'))->toBe(1);
    A::assertInvariants($task);
})->repeat(3);
