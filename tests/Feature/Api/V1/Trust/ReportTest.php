<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 8: POST /reports flags a task, a user, a chat message or a
| rating for admin review (Phase 8). Nobody is told; the reporter gets only
| an echo. A task is hidden when limits.report_hide_count (3) different
| ID-verified (tier 2), active reporters have open reports on it (Q17, owner
| rule of fix round 1). Lower-tier reports are stored and counted but never
| hide. Report targets the reporter may not use answer 422 on target, the
| same as an unknown ulid.
*/

beforeEach(fn () => R::boot('reports.store', 'users.show'));

/**
 * An open, clean task of a poster with funds locked.
 */
function reportableTask(array $attributes = []): Task
{
    return A::lockedTask(T::poster(1000), 300, $attributes + ['title' => R::TITLE]);
}

/**
 * @param  array<string, mixed>  $query
 * @return list<string>
 */
function feedUlids(User $viewer, array $query = []): array
{
    return array_column(T::get($viewer, '/api/v1/tasks', $query)->assertOk()->json('data'), 'ulid');
}

/**
 * The feed queries the hidden-task test runs: every filter and both sorts.
 *
 * @return array<string, array<string, mixed>>
 */
function feedQueries(): array
{
    return [
        'default' => [],
        'newest' => ['sort' => 'newest'],
        'nearest' => ['sort' => 'nearest', 'lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG, 'radius_km' => 10],
        'category' => ['category' => 'car_wash'],
        'barangay' => ['barangay' => 'daro'],
        'min points' => ['min_points' => 100],
    ];
}

// --- each target type -----------------------------------------------------------

it('reports a task: 201 echo with exactly the report keys, stored under the task alias, naming the poster', function () {
    $task = reportableTask();
    $reporter = A::worker();
    $this->freezeSecond();

    $response = R::report($reporter, 'task', $task->ulid, 'scam', 'Mukhang scam ito');

    $response->assertCreated();
    expect(array_keys($response->json('data')))->toEqualCanonicalizing(R::REPORT_KEYS)
        ->and($response->json('data'))->toBe(['type' => 'task', 'target' => $task->ulid, 'reason' => 'scam', 'status' => 'open', 'created_at' => now()->utc()->toIso8601ZuluString()]);
    A::assertNoKeys($response->json(), R::TRUST_FORBIDDEN_KEYS);

    $row = DB::table('reports')->sole();
    expect($row->reportable_type)->toBe('task')
        ->and((int) $row->reportable_id)->toBe($task->id)
        ->and((int) $row->reporter_id)->toBe($reporter->id)
        ->and((int) $row->reported_user_id)->toBe($task->poster_id)
        ->and($row->reason)->toBe('scam')
        ->and($row->details)->toBe('Mukhang scam ito')
        ->and($row->status)->toBe('open')
        ->and((int) $task->fresh()->report_count)->toBe(1)
        ->and(R::reportsReceived($task->poster))->toBe(1);
});

it('reports a user: stored under the user alias, naming that user', function () {
    $reported = A::worker();
    $reporter = A::worker();

    R::report($reporter, 'user', $reported->ulid, 'harassment')->assertCreated();

    $row = DB::table('reports')->sole();
    expect($row->reportable_type)->toBe('user')
        ->and((int) $row->reportable_id)->toBe($reported->id)
        ->and((int) $row->reported_user_id)->toBe($reported->id)
        ->and(R::reportsReceived($reported))->toBe(1)
        ->and(R::reportsReceived($reporter))->toBe(0);
});

it('reports a chat message of the reporter\'s pairing: stored under the chat_message alias, naming the sender', function () {
    [$poster, $worker] = R::pair();
    $task = W::assigned($poster, $worker);
    $message = W::chat($task, $worker, 'Bayaran mo ako sa labas ng app');

    R::report($poster, 'chat_message', $message->ulid, 'scam')->assertCreated();

    $row = DB::table('reports')->sole();
    expect($row->reportable_type)->toBe('chat_message')
        ->and((int) $row->reportable_id)->toBe($message->id)
        ->and((int) $row->reported_user_id)->toBe($worker->id)
        ->and(R::reportsReceived($worker))->toBe(1)
        ->and((int) $task->fresh()->report_count)->toBe(0);
});

it('reports a visible rating: stored under the rating alias, naming the rater', function () {
    [$poster, $worker] = R::pair();
    $task = R::completed($poster, $worker);
    $rating = R::rating($task, $poster, 1, visible: true, comment: 'Pangit ang trabaho');

    R::report($worker, 'rating', $rating->ulid, 'harassment')->assertCreated();

    $row = DB::table('reports')->sole();
    expect($row->reportable_type)->toBe('rating')
        ->and((int) $row->reportable_id)->toBe($rating->id)
        ->and((int) $row->reported_user_id)->toBe($poster->id)
        ->and(R::reportsReceived($poster))->toBe(1);
});

it('lets anyone signed in report a visible rating they did not write', function () {
    [$poster, $worker] = R::pair();
    $rating = R::rating(R::completed($poster, $worker), $poster, 1, visible: true);

    R::report(A::worker(), 'rating', $rating->ulid, 'fake')->assertCreated();
});

it('accepts each of the seven reasons (:dataset)', function (string $reason) {
    R::report(A::worker(), 'user', A::worker()->ulid, $reason)->assertCreated();
})->with(['prohibited', 'scam', 'harassment', 'fake', 'spam', 'unsafe', 'other']);

it('stores the details as written, contacts included, and never echoes them', function () {
    $reported = A::worker();

    $response = R::report(A::worker(), 'user', $reported->ulid, 'scam', 'Pinapadala sa 09171234567 ang bayad')->assertCreated();

    expect(DB::table('reports')->value('details'))->toBe('Pinapadala sa 09171234567 ang bayad')
        ->and((string) $response->getContent())->not->toContain('09171234567')
        ->not->toContain('Pinapadala');
});

it('tells nobody: the reported user and the reporter get no notification', function () {
    $task = reportableTask();
    $reporter = A::worker();
    W::devices($task->poster, 1);

    R::report($reporter, 'task', $task->ulid, 'scam')->assertCreated();
    R::report($reporter, 'user', $task->poster->ulid, 'scam')->assertCreated();

    expect(A::noticeCount(null))->toBe(0)
        ->and(W::pushes())->toHaveCount(0);
});

it('does not show the report on the reported task or profile', function () {
    $task = reportableTask();
    $reporter = A::worker();
    R::report($reporter, 'task', $task->ulid, 'scam', 'Planted report details')->assertCreated();

    foreach ([W::show($task->poster, $task), T::get($task->poster, '/api/v1/users/'.$task->poster->ulid), T::get($task->poster, '/api/v1/me/tasks')] as $response) {
        $response->assertOk();
        expect((string) $response->getContent())->not->toContain('Planted report details')
            ->not->toContain($reporter->ulid)
            ->not->toContain('report_count');
    }
});

it('changes no standing and no version', function () {
    $task = reportableTask();

    R::report(A::worker(), 'task', $task->ulid, 'scam')->assertCreated();
    R::report(A::worker(), 'user', $task->poster->ulid, 'scam')->assertCreated();

    expect(A::standing($task->poster))->toBe(100)
        ->and($task->fresh()->version)->toBe($task->version);
});

// --- duplicates -----------------------------------------------------------------

it('answers a second report of the same target by the same reporter with 200 and the original, counting nothing twice (:dataset)', function (string $type) {
    [$poster, $worker] = R::pair();
    $task = W::assigned($poster, $worker);
    $targets = [
        'task' => [$task->ulid, $worker],
        'user' => [$poster->ulid, $worker],
        'chat_message' => [W::chat($task, $poster, 'Ayaw ko na')->ulid, $worker],
        'rating' => [R::rating(R::completed($poster, $worker), $poster, 2, visible: true)->ulid, $worker],
    ];
    [$target, $reporter] = $targets[$type];
    $first = R::report($reporter, $type, $target, 'scam', 'Una')->assertCreated();
    $count = (int) $task->fresh()->report_count;
    $received = R::reportsReceived($poster);

    $second = R::report($reporter, $type, $target, 'harassment', 'Pangalawa');

    $second->assertOk();
    expect($second->json('data'))->toBe($first->json('data'))
        ->and(DB::table('reports')->count())->toBe(1)
        ->and(DB::table('reports')->value('details'))->toBe('Una')
        ->and((int) $task->fresh()->report_count)->toBe($count)
        ->and(R::reportsReceived($poster))->toBe($received);
})->with(['task', 'user', 'chat_message', 'rating']);

// --- hiding a task --------------------------------------------------------------

it('hides an open clean task on the third report by three ID-verified reporters', function () {
    $task = reportableTask();
    $viewer = A::worker();
    expect(feedUlids($viewer))->toContain($task->ulid);
    [$a, $b, $c] = [A::worker(2), A::worker(2), A::worker(2)];

    R::report($a, 'task', $task->ulid, 'scam')->assertCreated();
    R::report($b, 'task', $task->ulid, 'scam')->assertCreated();
    expect($task->fresh()->moderation)->toBe(TaskModeration::Clean);
    R::report($c, 'task', $task->ulid, 'scam')->assertCreated();

    $fresh = $task->fresh();
    expect($fresh->moderation)->toBe(TaskModeration::Hidden)
        ->and((int) $fresh->report_count)->toBe(3)
        ->and($fresh->version)->toBe($task->version)
        ->and($fresh->status)->toBe(TaskStatus::Open)
        ->and(A::noticeCount(null))->toBe(0);
    R::assertTaskTrustInvariants($fresh);
});

it('drops a hidden task from every feed filter and both sorts (:dataset)', function (array $query) {
    $task = reportableTask();
    $viewer = A::worker();
    expect(feedUlids($viewer, $query))->toContain($task->ulid);

    foreach ([A::worker(2), A::worker(2), A::worker(2)] as $reporter) {
        R::report($reporter, 'task', $task->ulid, 'scam')->assertCreated();
    }

    expect(feedUlids($viewer, $query))->not->toContain($task->ulid);
})->with(fn () => array_map(fn (array $q) => [$q], feedQueries()));

it('answers 404 to a stranger and to a new applicant of a hidden task, and lets its poster see it as hidden', function () {
    $task = reportableTask();

    foreach ([A::worker(2), A::worker(2), A::worker(2)] as $reporter) {
        R::report($reporter, 'task', $task->ulid, 'scam')->assertCreated();
    }

    assertErrorShape(W::show(A::worker(), $task), 404, 'NOT_FOUND');
    assertErrorShape(A::apply(A::worker(), $task), 404, 'NOT_FOUND');
    $mine = collect(T::get($task->poster, '/api/v1/me/tasks')->assertOk()->json('data'))->firstWhere('ulid', $task->ulid);
    expect($mine['moderation'])->toBe('hidden')
        ->and(W::show($task->poster, $task)->assertOk()->json('data.moderation'))->toBe('hidden');
});

it('refuses the poster\'s pick of an existing applicant on a hidden task with 409 TASK_UNDER_REVIEW', function () {
    $task = reportableTask();
    [[, $application]] = A::pendingApplicants($task, 1);

    foreach ([A::worker(2), A::worker(2), A::worker(2)] as $reporter) {
        R::report($reporter, 'task', $task->ulid, 'scam')->assertCreated();
    }

    assertErrorShape(A::accept($task->poster, $application), 409, 'TASK_UNDER_REVIEW');
    expect($task->fresh()->status)->toBe(TaskStatus::Open);
});

it('counts only ID-verified reporters towards hiding: two tier-0 and two tier-1 reports keep it visible (Q17)', function () {
    $task = reportableTask();

    foreach ([A::worker(0), A::worker(0), A::worker(), A::worker(), A::worker(2), A::worker(2)] as $reporter) {
        R::report($reporter, 'task', $task->ulid, 'spam')->assertCreated();
    }

    expect($task->fresh()->moderation)->toBe(TaskModeration::Clean)
        ->and((int) $task->fresh()->report_count)->toBe(6);

    R::report(A::worker(2), 'task', $task->ulid, 'spam')->assertCreated();

    expect($task->fresh()->moderation)->toBe(TaskModeration::Hidden)
        ->and((int) $task->fresh()->report_count)->toBe(7);
});

it('stores and counts three profile-complete reports without hiding the task', function () {
    $task = reportableTask();
    $poster = $task->poster;

    foreach ([A::worker(), A::worker(), A::worker()] as $reporter) {
        R::report($reporter, 'task', $task->ulid, 'scam')->assertCreated();
    }

    expect($task->fresh()->moderation)->toBe(TaskModeration::Clean)
        ->and((int) $task->fresh()->report_count)->toBe(3)
        ->and(DB::table('reports')->where('reportable_id', $task->id)->count())->toBe(3)
        ->and(R::reportsReceived($poster))->toBe(3)
        ->and(feedUlids(A::worker()))->toContain($task->ulid);
});

it('does not count a dismissed report towards hiding', function () {
    $task = reportableTask();
    R::reportRow(A::worker(2), 'task', $task->id, $task->poster_id, 'dismissed');
    R::reportRow(A::worker(2), 'task', $task->id, $task->poster_id);
    DB::table('tasks')->where('id', $task->id)->update(['report_count' => 2]);

    R::report(A::worker(2), 'task', $task->ulid, 'scam')->assertCreated();

    expect($task->fresh()->moderation)->toBe(TaskModeration::Clean)
        ->and((int) $task->fresh()->report_count)->toBe(3);

    R::report(A::worker(2), 'task', $task->ulid, 'scam')->assertCreated();

    expect($task->fresh()->moderation)->toBe(TaskModeration::Hidden);
});

it('does not count a reporter whose account was suspended since', function () {
    $task = reportableTask();
    [$a, $b] = [A::worker(2), A::worker(2)];
    R::report($a, 'task', $task->ulid, 'scam')->assertCreated();
    R::report($b, 'task', $task->ulid, 'scam')->assertCreated();
    R::suspend($a);

    R::report(A::worker(2), 'task', $task->ulid, 'scam')->assertCreated();

    expect($task->fresh()->moderation)->toBe(TaskModeration::Clean);
});

it('hides a held task on the third report too', function () {
    [$poster, $worker] = R::pair();
    $task = W::assigned($poster, $worker);
    DB::table('tasks')->where('id', $task->id)->update(['moderation' => 'held', 'report_count' => 2]);
    DB::table('users')->where('id', $worker->id)->update(['tier' => 2]);
    R::reportRow(A::worker(2), 'task', $task->id, $poster->id);
    R::reportRow(A::worker(2), 'task', $task->id, $poster->id);

    R::report($worker, 'task', $task->ulid, 'unsafe')->assertCreated();

    expect($task->fresh()->moderation)->toBe(TaskModeration::Hidden)
        ->and((int) $task->fresh()->report_count)->toBe(3);
});

it('follows limits.report_hide_count', function () {
    A::setLimit('report_hide_count', 2);
    $task = reportableTask();

    R::report(A::worker(2), 'task', $task->ulid, 'scam')->assertCreated();
    R::report(A::worker(2), 'task', $task->ulid, 'scam')->assertCreated();

    expect($task->fresh()->moderation)->toBe(TaskModeration::Hidden);
});

it('lets the poster and the worker of an assigned task hidden by reports carry on: start, chat, proof and confirm', function () {
    [$poster, $worker] = R::pair();
    $task = W::assigned($poster, $worker);
    DB::table('tasks')->where('id', $task->id)->update(['moderation' => 'hidden', 'report_count' => 3]);

    W::startNear($worker, $task)->assertOk();
    W::say($poster, $task, 'Salamat po')->assertCreated();
    W::say($worker, $task, 'Walang anuman')->assertCreated();
    W::proof($worker, $task, ['note' => 'Tapos na po'])->assertOk();
    W::confirm($poster, $task)->assertOk();

    expect($task->fresh()->status)->toBe(TaskStatus::Completed)
        ->and(W::settleGroups($task))->toBe(1);
});

it('lets the worker of an assigned task report it and keeps the task assigned', function () {
    [$poster, $worker] = R::pair();
    $task = W::assigned($poster, $worker);

    R::report($worker, 'task', $task->ulid, 'unsafe', 'Delikado ang lugar')->assertCreated();

    expect($task->fresh()->status)->toBe(TaskStatus::Assigned)
        ->and((int) $task->fresh()->report_count)->toBe(1);
});

it('takes the worker\'s complaint about a poster as a user report', function () {
    [$poster, $worker] = R::pair();
    W::assigned($poster, $worker);

    R::report($worker, 'user', $poster->ulid, 'scam', 'Ayaw mobayad')->assertCreated();

    expect((int) DB::table('reports')->value('reported_user_id'))->toBe($poster->id)
        ->and(DB::table('reports')->value('details'))->toBe('Ayaw mobayad');
});

// --- refused targets: 422 on target ---------------------------------------------

it('refuses a target the reporter may not report with 422 on target and writes nothing (:dataset)', function (Closure $make) {
    [$reporter, $type, $target] = $make();

    AuthFixtures::assertValidationError(R::report($reporter, $type, $target, 'scam'), 'target');

    expect(DB::table('reports')->count())->toBe(0)
        ->and((int) DB::table('user_stats')->sum('reports_received'))->toBe(0)
        ->and((int) DB::table('tasks')->sum('report_count'))->toBe(0);
})->with([
    'own task' => [function () {
        $task = reportableTask();

        return [$task->poster, 'task', $task->ulid];
    }],
    'self' => [function () {
        $user = A::worker();

        return [$user, 'user', $user->ulid];
    }],
    'own chat message' => [function () {
        [$poster, $worker] = R::pair();

        return [$worker, 'chat_message', W::chat(W::assigned($poster, $worker), $worker, 'Ako ito')->ulid];
    }],
    'system message' => [function () {
        [$poster, $worker] = R::pair();

        return [$poster, 'chat_message', W::chat(W::assigned($poster, $worker), null, 'Ben started the task.')->ulid];
    }],
    'chat message of another pairing (released worker)' => [function () {
        [$poster, $worker] = R::pair();
        $task = W::assigned($poster, $worker);
        $released = A::worker();
        TaskReleasedWorker::factory()->create(['task_id' => $task->id, 'worker_id' => $released->id]);

        return [$released, 'chat_message', W::chat($task, $poster, 'Para kay Ben lang ito')->ulid];
    }],
    'chat message of a stranger\'s task' => [function () {
        [$poster, $worker] = R::pair();

        return [A::worker(), 'chat_message', W::chat(W::assigned($poster, $worker), $poster, 'Hello')->ulid];
    }],
    'hidden rating' => [function () {
        [$poster, $worker] = R::pair();

        return [$worker, 'rating', R::rating(R::completed($poster, $worker), $poster, 1)->ulid];
    }],
    'own rating' => [function () {
        [$poster, $worker] = R::pair();

        return [$poster, 'rating', R::rating(R::completed($poster, $worker), $poster, 1, visible: true)->ulid];
    }],
    'held task of someone else' => [function () {
        return [A::worker(), 'task', reportableTask(['moderation' => TaskModeration::Held])->ulid];
    }],
    'completed task of strangers' => [function () {
        [$poster, $worker] = R::pair();

        return [A::worker(), 'task', R::completed($poster, $worker)->ulid];
    }],
    'closed user' => [function () {
        $closed = A::worker();
        $closed->forceFill(['status' => 'closed'])->save();

        return [A::worker(), 'user', $closed->ulid];
    }],
    'unknown task' => [fn () => [A::worker(), 'task', '01JBF6Q2M8R4T6V8X0Z2B4D6F8']],
    'unknown user' => [fn () => [A::worker(), 'user', '01JBF6Q2M8R4T6V8X0Z2B4D6F8']],
    'unknown chat message' => [fn () => [A::worker(), 'chat_message', '01JBF6Q2M8R4T6V8X0Z2B4D6F8']],
    'unknown rating' => [fn () => [A::worker(), 'rating', '01JBF6Q2M8R4T6V8X0Z2B4D6F8']],
    'not a ulid' => [fn () => [A::worker(), 'user', 'not-a-ulid']],
]);

it('answers an unknown target and a forbidden one with the same body', function () {
    $held = reportableTask(['moderation' => TaskModeration::Held]);
    $reporter = A::worker();

    $unknown = R::report($reporter, 'task', '01JBF6Q2M8R4T6V8X0Z2B4D6F8', 'scam');
    $forbidden = R::report($reporter, 'task', $held->ulid, 'scam');

    expect($forbidden->getStatusCode())->toBe(422)
        ->and($forbidden->json())->toBe($unknown->json());
});

it('refuses a type outside task, user, chat_message and rating with 422 on type (:dataset)', function (string $type) {
    AuthFixtures::assertValidationError(R::report(A::worker(), $type, A::worker()->ulid, 'scam'), 'type');
})->with(['application', 'dispute', 'report', '']);

it('refuses a reason outside the seven with 422 on reason', function () {
    AuthFixtures::assertValidationError(R::report(A::worker(), 'user', A::worker()->ulid, 'rude'), 'reason');
    expect(DB::table('reports')->count())->toBe(0);
});

it('refuses details over 500 characters or with invisible characters with 422 on details (:dataset)', function (string $details) {
    AuthFixtures::assertValidationError(R::report(A::worker(), 'user', A::worker()->ulid, 'scam', $details), 'details');
    expect(DB::table('reports')->count())->toBe(0);
})->with(['501 characters' => str_repeat('a', 501), 'zero-width space' => "Scam\u{200B}ito"]);

it('accepts 500 characters of details', function () {
    R::report(A::worker(), 'user', A::worker()->ulid, 'scam', str_repeat('a', 500))->assertCreated();
});

it('refuses a missing type, target or reason with 422 on that field (:dataset)', function (string $missing) {
    $body = ['type' => 'user', 'target' => A::worker()->ulid, 'reason' => 'scam'];
    unset($body[$missing]);

    AuthFixtures::assertValidationError(A::call(A::worker(), 'POST', '/api/v1/reports', $body), $missing);
})->with(['type', 'target', 'reason']);

it('refuses a suspended reporter with 403 ACCOUNT_SUSPENDED', function () {
    $reporter = A::worker();
    R::suspend($reporter);

    assertErrorShape(R::report($reporter, 'user', A::worker()->ulid, 'scam'), 403, 'ACCOUNT_SUSPENDED');
    expect(DB::table('reports')->count())->toBe(0);
});

it('ignores client-sent reporter, reported user, status and action', function () {
    $reported = A::worker();
    $other = A::worker();
    $reporter = A::worker();

    R::report($reporter, 'user', $reported->ulid, 'scam', null, ['reporter_id' => $other->id, 'reported_user_id' => $other->id, 'status' => 'actioned', 'action_taken' => 'suspended'])->assertCreated();

    $row = DB::table('reports')->sole();
    expect((int) $row->reporter_id)->toBe($reporter->id)
        ->and((int) $row->reported_user_id)->toBe($reported->id)
        ->and($row->status)->toBe('open')
        ->and($row->action_taken)->toBeNull();
});

it('accepts an applicant reporting the open task they applied to', function () {
    $task = reportableTask();
    $applicant = A::worker();
    A::application($task, $applicant, ['status' => ApplicationStatus::Pending]);

    R::report($applicant, 'task', $task->ulid, 'fake')->assertCreated();
});
