<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use App\Services\RatingService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 3: POST /tasks/{ulid}/rating. One rating per side of a completed
| task, 1-5 stars and an optional masked comment. A rating stays hidden until
| both sides have rated or timers.rating_reveal_days (7) passed since the
| completion; only visible ratings count in user_stats and, for ratings of the
| worker, in user_category_stats. The window closes timers.rating_window_days
| (14) after the completion. Expected averages come from R::average.
*/

beforeEach(fn () => R::boot('tasks.rating'));

/**
 * @return array{poster: User, worker: User, task: Task}
 */
function rateWorld(int|float $daysAgo = 0): array
{
    [$poster, $worker] = R::pair();

    return ['poster' => $poster, 'worker' => $worker, 'task' => R::completed($poster, $worker, $daysAgo)];
}

it('stores the poster\'s rating of the worker: 201, the own rating keys, hidden, and no stats yet', function () {
    $w = rateWorld();
    $this->freezeSecond();

    $response = R::rate($w['poster'], $w['task'], 5, 'Salamat, ang limpyo!');

    $response->assertCreated();
    $data = $response->json('data');
    $row = DB::table('ratings')->where('task_id', $w['task']->id)->sole();
    expect(array_keys($data))->toEqualCanonicalizing(R::RATING_KEYS)
        ->and($data['ulid'])->toBe($row->ulid)
        ->and($data['stars'])->toBe(5)
        ->and($data['comment'])->toBe('Salamat, ang limpyo!')
        ->and($data['role_of_rated'])->toBe('worker')
        ->and($data['visible'])->toBeFalse()
        ->and($data['created_at'])->toBe(now()->utc()->toIso8601ZuluString())
        ->and((int) $row->from_user_id)->toBe($w['poster']->id)
        ->and((int) $row->to_user_id)->toBe($w['worker']->id)
        ->and($row->role_of_rated)->toBe('worker')
        ->and((bool) $row->visible)->toBeFalse()
        ->and(R::ratingStats($w['worker']))->toBe(['avg' => '0.0', 'count' => 0, 'sum' => 0])
        ->and(R::categoryRating($w['worker']))->toBeIn([null, ['sum' => 0, 'count' => 0]]);
    A::assertNoKeys($response->json(), R::TRUST_FORBIDDEN_KEYS);
});

it('marks only the poster as having rated, without a version bump', function () {
    $w = rateWorld();

    R::rate($w['poster'], $w['task'], 5)->assertCreated();

    $fresh = $w['task']->fresh();
    expect((bool) $fresh->poster_rated)->toBeTrue()
        ->and((bool) $fresh->worker_rated)->toBeFalse()
        ->and($fresh->version)->toBe($w['task']->version)
        ->and($fresh->status)->toBe(TaskStatus::Completed);
});

it('sends the worker a rate_reminder as a row and a push, without the stars or the comment', function () {
    $w = rateWorld();
    W::devices($w['worker'], 1);

    R::rate($w['poster'], $w['task'], 5, 'Salamat, ang limpyo!')->assertCreated();

    $notices = A::notices($w['worker'], 'rate_reminder');
    expect($notices)->toHaveCount(1)
        ->and($notices[0]['data']['task_ulid'])->toBe($w['task']->ulid)
        ->and($notices[0]['data']['body'])->toContain('Ana')
        ->and(W::pushKinds($w['worker']))->toBe(['rate_reminder'])
        ->and(A::noticeCount($w['poster']))->toBe(0);

    $text = R::noticeText($w['worker']).' '.W::pushes($w['worker'])->map(fn ($p) => $p['message']->title.' '.$p['message']->body)->implode(' ');
    expect($text)->not->toContain('5')
        ->not->toContain('Salamat')
        ->not->toContain('limpyo');
});

it('reveals both ratings when the worker rates second, counts them and sends no second reminder', function () {
    $w = rateWorld();
    R::rate($w['poster'], $w['task'], 5, 'Salamat, ang limpyo!')->assertCreated();

    $response = R::rate($w['worker'], $w['task'], 4, 'Mabait si Ana')->assertCreated();

    expect($response->json('data.visible'))->toBeTrue()
        ->and($response->json('data.role_of_rated'))->toBe('poster')
        ->and(DB::table('ratings')->where('task_id', $w['task']->id)->where('visible', true)->count())->toBe(2)
        ->and(R::ratingStats($w['worker']))->toBe(['avg' => '5.0', 'count' => 1, 'sum' => 5])
        ->and(R::ratingStats($w['poster']))->toBe(['avg' => '4.0', 'count' => 1, 'sum' => 4])
        ->and(R::categoryRating($w['worker']))->toBe(['sum' => 5, 'count' => 1])
        ->and(R::categoryRating($w['poster']))->toBeIn([null, ['sum' => 0, 'count' => 0]])
        ->and(A::noticeCount($w['poster'], 'rate_reminder'))->toBe(0)
        ->and(A::noticeCount($w['worker'], 'rate_reminder'))->toBe(1)
        ->and((bool) $w['task']->fresh()->worker_rated)->toBeTrue();
    R::assertRatingInvariants();
});

it('reveals both when the worker rates first and the poster second', function () {
    $w = rateWorld();
    R::rate($w['worker'], $w['task'], 3)->assertCreated();
    expect(A::noticeCount($w['poster'], 'rate_reminder'))->toBe(1);

    R::rate($w['poster'], $w['task'], 2)->assertCreated();

    expect(R::ratingStats($w['poster']))->toBe(['avg' => '3.0', 'count' => 1, 'sum' => 3])
        ->and(R::ratingStats($w['worker']))->toBe(['avg' => '2.0', 'count' => 1, 'sum' => 2])
        ->and(R::categoryRating($w['worker']))->toBe(['sum' => 2, 'count' => 1]);
    R::assertRatingInvariants();
});

it('averages a worker\'s visible ratings to one decimal (:dataset)', function (array $stars) {
    $worker = A::worker();

    foreach ($stars as $s) {
        $poster = T::poster(1000);
        $task = R::completed($poster, $worker);
        R::rate($poster, $task, $s)->assertCreated();
        R::rate($worker, $task, 5)->assertCreated();
    }

    $expected = R::average(array_sum($stars), count($stars));
    expect(R::ratingStats($worker))->toBe(['avg' => $expected, 'count' => count($stars), 'sum' => array_sum($stars)])
        ->and(R::categoryRating($worker))->toBe(['sum' => array_sum($stars), 'count' => count($stars)]);
    R::assertRatingInvariants();
})->with([
    '5, 4, 4 -> 4.3' => [[5, 4, 4]],
    '5, 4 -> 4.5' => [[5, 4]],
    '1 -> 1.0' => [[1]],
    '5, 5, 4, 4, 4, 4 -> 4.3' => [[5, 5, 4, 4, 4, 4]],
    '2, 3, 3 -> 2.7' => [[2, 3, 3]],
]);

it('computes the test averages independently: 4.3, 4.5, 1.0, 2.7, 0.0', function () {
    expect(R::average(13, 3))->toBe('4.3')
        ->and(R::average(9, 2))->toBe('4.5')
        ->and(R::average(1, 1))->toBe('1.0')
        ->and(R::average(8, 3))->toBe('2.7')
        ->and(R::average(0, 0))->toBe('0.0');
});

it('shows a first rating at once and counts it when the task was completed more than 7 days ago', function () {
    $w = rateWorld(8);

    $response = R::rate($w['poster'], $w['task'], 4)->assertCreated();

    expect($response->json('data.visible'))->toBeTrue()
        ->and(R::ratingStats($w['worker']))->toBe(['avg' => '4.0', 'count' => 1, 'sum' => 4])
        ->and(R::categoryRating($w['worker']))->toBe(['sum' => 4, 'count' => 1]);
    R::assertRatingInvariants();
});

it('reveals at exactly 7 days and 1 minute, and keeps hidden at 6 days 23 hours', function () {
    $w = rateWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['completed_at' => now()->subDays(7)->subMinute()]);
    $other = rateWorld();
    DB::table('tasks')->where('id', $other['task']->id)->update(['completed_at' => now()->subDays(6)->subHours(23)]);

    expect(R::rate($w['poster'], $w['task'], 4)->assertCreated()->json('data.visible'))->toBeTrue()
        ->and(R::rate($other['poster'], $other['task'], 4)->assertCreated()->json('data.visible'))->toBeFalse()
        ->and(R::ratingStats($other['worker'])['count'])->toBe(0);
});

it('still sends the rate_reminder for a first rating that is visible at once', function () {
    $w = rateWorld(8);

    R::rate($w['poster'], $w['task'], 4)->assertCreated();

    expect(A::noticeCount($w['worker'], 'rate_reminder'))->toBe(1);
});

it('follows timers.rating_reveal_days', function () {
    W::setSetting('timers', 'rating_reveal_days', 2);
    $w = rateWorld(3);

    expect(R::rate($w['poster'], $w['task'], 4)->assertCreated()->json('data.visible'))->toBeTrue();
});

it('accepts a rating 13 days 23 hours 59 minutes after completion', function () {
    $w = rateWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['completed_at' => now()->subDays(14)->addMinute()]);

    R::rate($w['poster'], $w['task'], 3)->assertCreated();
});

it('refuses a rating after the 14-day window with 409 RATING_CLOSED and rate_until (:dataset)', function (int $minutesPast) {
    $w = rateWorld();
    $completedAt = now()->subDays(14)->subMinutes($minutesPast)->startOfSecond();
    DB::table('tasks')->where('id', $w['task']->id)->update(['completed_at' => $completedAt]);

    $response = R::rate($w['poster'], $w['task'], 3);

    assertErrorShape($response, 409, 'RATING_CLOSED');
    expect($response->json('errors'))->toBe(['rate_until' => $completedAt->copy()->addDays(14)->utc()->toIso8601ZuluString()])
        ->and(DB::table('ratings')->count())->toBe(0)
        ->and(A::noticeCount($w['worker'], 'rate_reminder'))->toBe(0);
})->with(['one minute past' => 1, 'day 15' => 24 * 60]);

it('follows timers.rating_window_days', function () {
    W::setSetting('timers', 'rating_window_days', 3);
    $w = rateWorld(4);

    assertErrorShape(R::rate($w['poster'], $w['task'], 3), 409, 'RATING_CLOSED');
});

it('answers the same rating again with 200 and keeps one row and one reminder', function () {
    $w = rateWorld();
    $first = R::rate($w['poster'], $w['task'], 5, 'Salamat, ang limpyo!')->assertCreated();

    $second = R::rate($w['poster'], $w['task'], 5, 'Salamat, ang limpyo!');

    $second->assertOk();
    expect($second->json('data'))->toBe($first->json('data'))
        ->and(DB::table('ratings')->count())->toBe(1)
        ->and(A::noticeCount($w['worker'], 'rate_reminder'))->toBe(1);
});

it('compares a replay by the masked comment, so the same raw comment with a number is a replay', function () {
    $w = rateWorld();
    R::rate($w['poster'], $w['task'], 5, 'Text me 09171234567')->assertCreated();

    R::rate($w['poster'], $w['task'], 5, 'Text me 09171234567')->assertOk();

    expect(DB::table('ratings')->count())->toBe(1);
});

it('refuses a different rating by the same side with 409 ALREADY_RATED and rated_at (:dataset)', function (int $stars, ?string $comment) {
    $w = rateWorld();
    $this->freezeSecond();
    R::rate($w['poster'], $w['task'], 5, 'Salamat')->assertCreated();
    $this->travel(5)->minutes();

    $response = R::rate($w['poster'], $w['task'], $stars, $comment);

    assertErrorShape($response, 409, 'ALREADY_RATED');
    $row = DB::table('ratings')->sole();
    expect($response->json('errors'))->toBe(['rated_at' => Carbon::parse($row->created_at)->utc()->toIso8601ZuluString()])
        ->and((int) $row->stars)->toBe(5)
        ->and($row->comment)->toBe('Salamat');
})->with([
    'other stars' => [4, 'Salamat'],
    'other comment' => [5, 'Ayos lang'],
    'comment dropped' => [5, null],
]);

it('accepts the stars as a numeric string', function () {
    $w = rateWorld();

    R::rate($w['poster'], $w['task'], '5')->assertCreated();

    expect((int) DB::table('ratings')->value('stars'))->toBe(5);
});

it('refuses stars that are not a whole number from 1 to 5 with 422 on stars (:dataset)', function (mixed $stars) {
    $w = rateWorld();

    AuthFixtures::assertValidationError(R::rate($w['poster'], $w['task'], null, null, ['stars' => $stars]), 'stars');
    expect(DB::table('ratings')->count())->toBe(0);
})->with(['0' => 0, '6' => 6, '4.5' => 4.5, 'five' => 'five', 'null' => null, '-1' => -1]);

it('refuses a rating without stars with 422', function () {
    $w = rateWorld();

    AuthFixtures::assertValidationError(A::call($w['poster'], 'POST', '/api/v1/tasks/'.$w['task']->ulid.'/rating', ['comment' => 'Ayos']), 'stars');
});

it('accepts a 300-character comment and refuses 301 characters or invisible characters with 422 on comment (:dataset)', function (string $comment, bool $ok) {
    $w = rateWorld();

    $response = R::rate($w['poster'], $w['task'], 4, $comment);

    if ($ok) {
        $response->assertCreated();
    } else {
        AuthFixtures::assertValidationError($response, 'comment');
        expect(DB::table('ratings')->count())->toBe(0);
    }
})->with([
    '300 characters' => [str_repeat('a', 300), true],
    '301 characters' => [str_repeat('a', 301), false],
    'zero-width space' => ["Salamat\u{200B}po", false],
]);

it('stores a comment with a phone number masked, never the number', function () {
    $w = rateWorld();

    $response = R::rate($w['poster'], $w['task'], 4, 'Text me 09171234567')->assertCreated();

    expect(DB::table('ratings')->value('comment'))->toBe('Text me [number hidden]')
        ->and($response->json('data.comment'))->toBe('Text me [number hidden]')
        ->and((string) $response->getContent())->not->toContain('09171234567');
});

it('refuses a comment with a block word with 422 CONTENT_BLOCKED on comment, storing nothing', function () {
    R::blockWord();
    $w = rateWorld();

    A::assertBlocked(R::rate($w['poster'], $w['task'], 2, 'May '.R::BLOCK_WORD.' dito'), 'comment');

    expect(DB::table('ratings')->count())->toBe(0)
        ->and((bool) $w['task']->fresh()->poster_rated)->toBeFalse()
        ->and(A::noticeCount($w['worker']))->toBe(0);
});

it('refuses to rate a task that is :dataset with 409 INVALID_TRANSITION', function (TaskStatus $status) {
    [$poster, $worker] = R::pair();
    $task = W::assigned($poster, $worker);
    DB::table('tasks')->where('id', $task->id)->update(['status' => $status->value]);

    foreach ([$poster, $worker] as $rater) {
        $response = R::rate($rater, $task, 4);
        assertErrorShape($response, 409, 'INVALID_TRANSITION');
        expect($response->json('errors'))->toBe(['status' => $status->value]);
    }

    expect(DB::table('ratings')->count())->toBe(0);
})->with([TaskStatus::Assigned, TaskStatus::InProgress, TaskStatus::ProofSubmitted, TaskStatus::Disputed, TaskStatus::Cancelled]);

it('refuses the poster of an open task with 409 INVALID_TRANSITION', function () {
    $task = A::lockedTask(T::poster(1000));

    assertErrorShape(R::rate($task->poster, $task, 4), 409, 'INVALID_TRANSITION');
});

it('answers 404 to a stranger, a not-selected applicant and a released worker of a completed task', function () {
    $w = rateWorld();
    $applicant = A::worker();
    A::application($w['task'], $applicant, ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()]);
    $released = A::worker();
    TaskReleasedWorker::factory()->create(['task_id' => $w['task']->id, 'worker_id' => $released->id]);

    foreach ([A::worker(), $applicant, $released] as $user) {
        assertErrorShape(R::rate($user, $w['task'], 1), 404, 'NOT_FOUND');
    }

    assertErrorShape(R::rate($w['poster'], '01JBF6Q2M8R4T6V8X0Z2B4D6F8', 1), 404, 'NOT_FOUND');
    expect(DB::table('ratings')->count())->toBe(0);
});

it('refuses a stranger inside the service the way the policy does, before any status check, and writes nothing (:dataset)', function (TaskStatus $status) {
    $w = rateWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['status' => $status->value]);
    $stranger = A::worker();
    $notifications = DB::table('notifications')->count();

    try {
        app(RatingService::class)->rate($stranger, $w['task']->fresh(), 5, 'Hindi ako kasali sa gawaing ito.');
        $this->fail('A stranger was allowed to rate.');
    } catch (AuthorizationException $e) {
        expect($e->status())->toBe(404);
    }

    $task = DB::table('tasks')->where('id', $w['task']->id)->sole();
    expect(DB::table('ratings')->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe($notifications)
        ->and((bool) $task->poster_rated)->toBeFalse()
        ->and((bool) $task->worker_rated)->toBeFalse();
})->with([TaskStatus::Completed, TaskStatus::Cancelled]);

it('refuses a suspended party with 403 ACCOUNT_SUSPENDED', function () {
    $w = rateWorld();
    R::suspend($w['poster']);

    assertErrorShape(R::rate($w['poster'], $w['task'], 4), 403, 'ACCOUNT_SUSPENDED');
    expect(DB::table('ratings')->count())->toBe(0);
});

it('ignores client-sent to_user_id, visible, role_of_rated and from_user_id', function () {
    $w = rateWorld();
    $other = A::worker();

    R::rate($w['poster'], $w['task'], 4, null, ['to_user_id' => $other->id, 'visible' => true, 'role_of_rated' => 'poster', 'from_user_id' => $other->id])->assertCreated();

    $row = DB::table('ratings')->sole();
    expect((int) $row->to_user_id)->toBe($w['worker']->id)
        ->and((int) $row->from_user_id)->toBe($w['poster']->id)
        ->and($row->role_of_rated)->toBe('worker')
        ->and((bool) $row->visible)->toBeFalse()
        ->and(R::ratingStats($other)['count'])->toBe(0);
});

it('moves no points, changes no standing and keeps the version', function () {
    $w = rateWorld();
    $before = WF::state();
    $version = $w['task']->version;

    R::rate($w['poster'], $w['task'], 1)->assertCreated();
    R::rate($w['worker'], $w['task'], 1)->assertCreated();

    expect(WF::state())->toBe($before)
        ->and(A::standing($w['poster']))->toBe(100)
        ->and(A::standing($w['worker']))->toBe(100)
        ->and($w['task']->fresh()->version)->toBe($version);
});

it('updates each recipient\'s stats with one atomic UPDATE per user, in ascending user_id order, never read-modify-write', function () {
    $w = rateWorld();
    R::rating($w['task'], $w['poster'], 5);
    $queries = [];
    DB::listen(function (QueryExecuted $q) use (&$queries) {
        $queries[] = ['sql' => strtolower($q->sql), 'bindings' => $q->bindings];
    });

    R::rate($w['worker'], $w['task'], 4)->assertCreated();

    $updates = array_values(array_filter($queries, fn (array $q) => preg_match('/^update\s+`?user_stats`?\s/', $q['sql']) === 1 && str_contains($q['sql'], 'rating_sum')));
    expect($updates)->toHaveCount(2);

    foreach ($updates as $update) {
        expect($update['sql'])->toContain('rating_count')->toContain('rating_avg')->toContain('round(');
    }

    $ids = array_map(fn (array $q) => (int) end($q['bindings']), $updates);
    $sorted = $ids;
    sort($sorted);
    expect($ids)->toBe($sorted)
        ->and($ids)->toEqualCanonicalizing([$w['poster']->id, $w['worker']->id]);

    $reads = array_filter($queries, fn (array $q) => str_contains($q['sql'], 'user_stats') && str_starts_with($q['sql'], 'select') && str_contains($q['sql'], 'for update'));
    expect($reads)->toBe([]);
});

it('relies on MySQL evaluating the stats assignments left to right (the pinned statement)', function () {
    $user = A::worker(stats: ['rating_sum' => 9, 'rating_count' => 2, 'rating_avg' => 4.5]);

    DB::update('UPDATE user_stats SET rating_sum = rating_sum + ?, rating_count = rating_count + 1, rating_avg = ROUND(rating_sum / rating_count, 1), updated_at = ? WHERE user_id = ?', [4, now(), $user->id]);

    expect(R::ratingStats($user))->toBe(['avg' => R::average(13, 3), 'count' => 3, 'sum' => 13]);
});
