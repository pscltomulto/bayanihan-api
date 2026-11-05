<?php

use App\Jobs\RevealRatings;
use App\Models\Task;
use App\Services\RatingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 4: RevealRatings (hourly) shows the ratings of tasks completed
| timers.rating_reveal_days (7) ago whose other side never rated, and counts
| them, once. One-sided ratings are inserted directly.
*/

beforeEach(fn () => W::boot());

function revealRatings(): void
{
    app()->call([new RevealRatings, 'handle']);
}

/**
 * A completed task $minutes minutes ago with one hidden rating from the poster.
 *
 * @return array{0: Task, 1: object}
 */
function oneSided(int $minutes, int $stars = 4): array
{
    [$poster, $worker] = W::pair();
    $task = R::completedMinutesAgo($poster, $worker, $minutes);

    return [$task, R::rating($task, $poster, $stars)];
}

it('reveals a one-sided rating of a task completed 7 days and 1 minute ago and counts it', function () {
    [$task, $rating] = oneSided(7 * 24 * 60 + 1, 4);

    revealRatings();

    expect((bool) DB::table('ratings')->where('id', $rating->id)->value('visible'))->toBeTrue()
        ->and(R::ratingStats($task->worker_id))->toBe(['avg' => '4.0', 'count' => 1, 'sum' => 4])
        ->and(R::categoryRating($task->worker_id))->toBe(['sum' => 4, 'count' => 1]);
    R::assertRatingInvariants();
});

it('reveals a worker\'s rating of the poster without touching the category stats', function () {
    [$poster, $worker] = W::pair();
    $task = R::completedMinutesAgo($poster, $worker, 7 * 24 * 60 + 1);
    R::rating($task, $worker, 2);

    revealRatings();

    expect(R::ratingStats($poster))->toBe(['avg' => '2.0', 'count' => 1, 'sum' => 2])
        ->and(R::categoryRating($poster))->toBeIn([null, ['sum' => 0, 'count' => 0]])
        ->and(R::categoryRating($worker))->toBeIn([null, ['sum' => 0, 'count' => 0]]);
    R::assertRatingInvariants();
});

it('leaves a rating of a task completed 6 days 23 hours ago hidden', function () {
    [$task, $rating] = oneSided(6 * 24 * 60 + 23 * 60);

    revealRatings();

    expect((bool) DB::table('ratings')->where('id', $rating->id)->value('visible'))->toBeFalse()
        ->and(R::ratingStats($task->worker_id)['count'])->toBe(0);
});

it('follows timers.rating_reveal_days', function () {
    W::setSetting('timers', 'rating_reveal_days', 3);
    [$task, $rating] = oneSided(3 * 24 * 60 + 1);

    revealRatings();

    expect((bool) DB::table('ratings')->where('id', $rating->id)->value('visible'))->toBeTrue();
});

it('changes nothing when it runs a second time', function () {
    [$task] = oneSided(8 * 24 * 60, 5);
    revealRatings();
    $stats = DB::table('user_stats')->orderBy('user_id')->get()->all();
    $categories = DB::table('user_category_stats')->orderBy('user_id')->get()->all();
    $ratings = DB::table('ratings')->orderBy('id')->get()->all();

    revealRatings();

    expect(DB::table('user_stats')->orderBy('user_id')->get()->all())->toEqual($stats)
        ->and(DB::table('user_category_stats')->orderBy('user_id')->get()->all())->toEqual($categories)
        ->and(DB::table('ratings')->orderBy('id')->get()->all())->toEqual($ratings)
        ->and(R::ratingStats($task->worker_id)['count'])->toBe(1);
});

it('never counts a rating that is already visible again', function () {
    [$poster, $worker] = W::pair();
    $task = R::completedMinutesAgo($poster, $worker, 9 * 24 * 60);
    R::rating($task, $poster, 5, visible: true);
    DB::table('user_stats')->where('user_id', $worker->id)->update(['rating_sum' => 5, 'rating_count' => 1, 'rating_avg' => 5.0]);
    DB::table('user_category_stats')->insert(['user_id' => $worker->id, 'category_id' => T::category()->id, 'completed_count' => 0, 'rating_sum' => 5, 'rating_count' => 1]);

    revealRatings();

    expect(R::ratingStats($worker))->toBe(['avg' => '5.0', 'count' => 1, 'sum' => 5])
        ->and(R::categoryRating($worker))->toBe(['sum' => 5, 'count' => 1]);
});

it('counts once a task whose second rating arrived between the select and the lock', function () {
    [$poster, $worker] = W::pair();
    $task = R::completedMinutesAgo($poster, $worker, 7 * 24 * 60 + 5);
    R::rating($task, $poster, 5);
    $raced = false;
    DB::listen(function (QueryExecuted $query) use (&$raced, $worker, $task) {
        $sql = strtolower($query->sql);

        if (! $raced && str_starts_with($sql, 'select') && str_contains($sql, '`ratings`') && str_contains($sql, 'visible') && ! str_contains($sql, 'for update')) {
            $raced = true;
            app(RatingService::class)->rate($worker->fresh(), $task->fresh(), 3, null);
        }
    });

    revealRatings();

    expect($raced)->toBeTrue('RevealRatings ran no candidate select on ratings')
        ->and(DB::table('ratings')->where('task_id', $task->id)->where('visible', true)->count())->toBe(2)
        ->and(R::ratingStats($worker))->toBe(['avg' => '5.0', 'count' => 1, 'sum' => 5])
        ->and(R::ratingStats($poster))->toBe(['avg' => '3.0', 'count' => 1, 'sum' => 3]);
    R::assertRatingInvariants();
});

it('returns 0 from revealDue for a task whose ratings are already visible, and the number revealed otherwise', function () {
    [$task] = oneSided(8 * 24 * 60);

    expect(app(RatingService::class)->revealDue($task->fresh()))->toBe(1)
        ->and(app(RatingService::class)->revealDue($task->fresh()))->toBe(0)
        ->and(R::ratingStats($task->worker_id)['count'])->toBe(1);
});

it('reveals every due task in one run past a batch of 100', function () {
    $poster = T::poster(0);
    $worker = A::worker();
    $tasks = [];

    foreach (range(1, 101) as $i) {
        $tasks[] = $task = Task::factory()->create([
            'poster_id' => $poster->id, 'worker_id' => $worker->id, 'barangay_id' => T::barangay()->id, 'category_id' => T::category()->id,
            'status' => 'completed', 'completed_at' => now()->subDays(8), 'completed_by' => 'poster',
        ]);
        R::rating($task, $poster, 4);
    }

    revealRatings();

    expect(DB::table('ratings')->where('visible', false)->count())->toBe(0)
        ->and(R::ratingStats($worker))->toBe(['avg' => '4.0', 'count' => 101, 'sum' => 404]);
});

it('reports one task\'s failure and still reveals the others', function () {
    Exceptions::fake();
    [$bad] = oneSided(8 * 24 * 60);
    [$good, $goodRating] = oneSided(8 * 24 * 60, 5);
    $real = app(RatingService::class);
    $mock = Mockery::mock($real)->makePartial();
    $mock->shouldReceive('revealDue')->andReturnUsing(function (Task $task) use ($real, $bad) {
        if ($task->id === $bad->id) {
            throw new RuntimeException('reveal failed for task '.$task->id);
        }

        return $real->revealDue($task);
    });
    app()->instance(RatingService::class, $mock);

    revealRatings();

    expect((bool) DB::table('ratings')->where('id', $goodRating->id)->value('visible'))->toBeTrue()
        ->and(R::ratingStats($good->worker_id)['count'])->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'reveal failed'));
});

it('never changes a task\'s status, version or money', function () {
    [$task] = oneSided(8 * 24 * 60);
    $before = [$task->fresh()->status, $task->fresh()->version, DB::table('ledger_entries')->count(), DB::table('wallets')->orderBy('user_id')->get()->all()];

    revealRatings();

    expect([$task->fresh()->status, $task->fresh()->version, DB::table('ledger_entries')->count(), DB::table('wallets')->orderBy('user_id')->get()->all()])->toEqual($before);
});

it('is a queued job', function () {
    expect(is_subclass_of(RevealRatings::class, ShouldQueue::class))->toBeTrue();
});
