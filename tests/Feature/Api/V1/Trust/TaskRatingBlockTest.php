<?php

use App\Enums\ApplicationStatus;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 5: TaskResource.rating for the parties of a completed task:
| mine (the viewer's own rating), theirs (the other side's, only once
| visible), can_rate and rate_until (completed_at + 14 days). Null for
| everyone else and on any other status.
*/

beforeEach(fn () => R::boot('tasks.rating'));

/**
 * @return array{poster: User, worker: User, task: Task}
 */
function blockWorld(int $daysAgo = 0): array
{
    [$poster, $worker] = R::pair();

    return ['poster' => $poster, 'worker' => $worker, 'task' => R::completed($poster, $worker, $daysAgo)];
}

it('gives each party a rating block with can_rate true and rate_until 14 days after completion before anyone rated', function () {
    $w = blockWorld();
    $rateUntil = $w['task']->completed_at->copy()->addDays(14)->utc()->toIso8601ZuluString();

    foreach ([$w['poster'], $w['worker']] as $viewer) {
        $rating = W::show($viewer, $w['task'])->assertOk()->json('data.rating');
        expect(array_keys($rating))->toEqualCanonicalizing(R::TASK_RATING_KEYS)
            ->and($rating['mine'])->toBeNull()
            ->and($rating['theirs'])->toBeNull()
            ->and($rating['can_rate'])->toBeTrue()
            ->and($rating['rate_until'])->toBe($rateUntil);
    }
});

it('shows the poster their own rating as mine, and theirs null until the worker rates', function () {
    $w = blockWorld();
    R::rate($w['poster'], $w['task'], 5, 'Salamat')->assertCreated();

    $rating = W::show($w['poster'], $w['task'])->assertOk()->json('data.rating');

    expect(array_keys($rating['mine']))->toEqualCanonicalizing(R::RATING_KEYS)
        ->and($rating['mine']['stars'])->toBe(5)
        ->and($rating['mine']['visible'])->toBeFalse()
        ->and($rating['theirs'])->toBeNull()
        ->and($rating['can_rate'])->toBeFalse();
});

it('never shows the worker the poster\'s hidden rating', function () {
    $w = blockWorld();
    R::rate($w['poster'], $w['task'], 2, 'Planted hidden comment')->assertCreated();

    $response = W::show($w['worker'], $w['task'])->assertOk();

    expect($response->json('data.rating.theirs'))->toBeNull()
        ->and($response->json('data.rating.mine'))->toBeNull()
        ->and($response->json('data.rating.can_rate'))->toBeTrue()
        ->and((string) $response->getContent())->not->toContain('Planted hidden comment');
});

it('shows both ratings to both parties once both have rated', function () {
    $w = blockWorld();
    R::rate($w['poster'], $w['task'], 5, 'Salamat')->assertCreated();
    R::rate($w['worker'], $w['task'], 4, 'Mabait')->assertCreated();

    $asPoster = W::show($w['poster'], $w['task'])->assertOk()->json('data.rating');
    $asWorker = W::show($w['worker'], $w['task'])->assertOk()->json('data.rating');

    expect($asPoster['mine']['stars'])->toBe(5)
        ->and($asPoster['theirs']['stars'])->toBe(4)
        ->and($asPoster['theirs']['comment'])->toBe('Mabait')
        ->and(array_keys($asPoster['theirs']))->toEqualCanonicalizing(R::RATING_KEYS)
        ->and($asWorker['mine']['stars'])->toBe(4)
        ->and($asWorker['theirs']['stars'])->toBe(5)
        ->and($asWorker['can_rate'])->toBeFalse()
        ->and($asPoster['can_rate'])->toBeFalse();
});

it('shows a revealed one-sided rating to the other side as theirs', function () {
    $w = blockWorld(8);
    R::rating($w['task'], $w['poster'], 3, visible: true, comment: 'Late reveal');

    $rating = W::show($w['worker'], $w['task'])->assertOk()->json('data.rating');

    expect($rating['theirs']['stars'])->toBe(3)
        ->and($rating['theirs']['comment'])->toBe('Late reveal')
        ->and($rating['can_rate'])->toBeTrue();
});

it('sets can_rate false once the window closed', function () {
    $w = blockWorld(15);

    expect(W::show($w['poster'], $w['task'])->assertOk()->json('data.rating.can_rate'))->toBeFalse();
});

it('gives the poster exactly TASK_KEYS and the worker the non-poster keys plus location on a completed task', function () {
    $w = blockWorld();

    expect(array_keys(W::show($w['poster'], $w['task'])->assertOk()->json('data')))->toEqualCanonicalizing(T::TASK_KEYS)
        ->and(array_keys(W::show($w['worker'], $w['task'])->assertOk()->json('data')))->toEqualCanonicalizing([...array_diff(T::TASK_KEYS, T::POSTER_ONLY_KEYS), 'location']);
});

it('answers 404 to a stranger and a not-selected applicant of a completed task', function () {
    $w = blockWorld();
    $applicant = A::worker();
    A::application($w['task'], $applicant, ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()]);

    assertErrorShape(W::show(A::worker(), $w['task']), 404, 'NOT_FOUND');
    assertErrorShape(W::show($applicant, $w['task']), 404, 'NOT_FOUND');
});

it('gives a stranger and an applicant of an open task null rating, dispute and cancel_request', function () {
    $task = A::lockedTask(T::poster(1000));
    $applicant = A::worker();
    A::application($task, $applicant);

    foreach ([A::worker(), $applicant] as $viewer) {
        $data = W::show($viewer, $task)->assertOk()->json('data');
        expect($data)->toHaveKeys(['rating', 'dispute', 'cancel_request'])
            ->and($data['rating'])->toBeNull()
            ->and($data['dispute'])->toBeNull()
            ->and($data['cancel_request'])->toBeNull()
            ->and($data)->not->toHaveKey('no_start_cancel_at');
    }
});

it('gives the parties a null rating block on every status but completed (:dataset)', function (string $status) {
    [$poster, $worker] = R::pair();
    $task = W::assigned($poster, $worker);
    DB::table('tasks')->where('id', $task->id)->update(['status' => $status]);

    foreach ([$poster, $worker] as $viewer) {
        $data = W::show($viewer, $task)->assertOk()->json('data');
        expect($data)->toHaveKey('rating')
            ->and($data['rating'])->toBeNull();
    }
})->with(['assigned', 'in_progress', 'proof_submitted', 'disputed', 'cancelled']);
