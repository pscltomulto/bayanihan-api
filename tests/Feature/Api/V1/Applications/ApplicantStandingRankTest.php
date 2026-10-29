<?php

use App\Enums\StandingReason;
use App\Models\Application;
use App\Models\Task;
use App\Models\User;
use App\Services\StandingService;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;

/*
| Applicants are ranked by the worker's live standing band first (descending),
| then by the chosen sort. The stored match_score never folds standing in.
*/

beforeEach(fn () => A::boot());

/**
 * The worked example of design/phase-5-plan.html section 13.
 *
 * @return array{task: Task, apps: array<string, string>, workers: array<string, User>}
 */
function standingExample(): array
{
    $task = A::task(T::poster(0));
    $rows = [
        'ben' => [100, 87],
        'carla' => [100, 50],
        'ella' => [90, 41],
        'dodong' => [70, 55],
    ];
    $apps = [];
    $workers = [];

    foreach ($rows as $name => [$standing, $score]) {
        $workers[$name] = A::worker(standing: $standing);
        $apps[$name] = A::application($task, $workers[$name], ['match_score' => $score])->ulid;
    }

    return ['task' => $task, 'apps' => $apps, 'workers' => $workers];
}

/**
 * Five workers over three bands; inside a band the order is the same in every sort, and the
 * band-1 and band-0 workers beat the band-2 workers on every measure.
 *
 * @return array{task: Task, apps: array<string, string>}
 */
function bandedApplicants(): array
{
    $task = A::task(T::poster(0));
    $base = now()->startOfSecond();
    $rows = [
        'a' => ['standing' => 100, 'stats' => ['rating_avg' => 3.0, 'rating_count' => 4, 'rating_sum' => 12, 'tasks_done' => 2], 'app' => ['match_score' => 40, 'category_done' => 0, 'distance_m' => 3000, 'earliest_start_at' => $base->copy()->addHours(3)]],
        'b' => ['standing' => 85, 'stats' => ['rating_avg' => 4.0, 'rating_count' => 5, 'rating_sum' => 20, 'tasks_done' => 5], 'app' => ['match_score' => 60, 'category_done' => 1, 'distance_m' => 1500, 'earliest_start_at' => $base->copy()->addHours(2)]],
        'c' => ['standing' => 70, 'stats' => ['rating_avg' => 5.0, 'rating_count' => 20, 'rating_sum' => 100, 'tasks_done' => 40], 'app' => ['match_score' => 95, 'category_done' => 5, 'distance_m' => 100, 'earliest_start_at' => $base]],
        'd' => ['standing' => 30, 'stats' => ['rating_avg' => 4.9, 'rating_count' => 10, 'rating_sum' => 49, 'tasks_done' => 30], 'app' => ['match_score' => 90, 'category_done' => 4, 'distance_m' => 200, 'earliest_start_at' => $base->copy()->addHour()]],
        'e' => ['standing' => 60, 'stats' => ['rating_avg' => 2.0, 'rating_count' => 3, 'rating_sum' => 6, 'tasks_done' => 1], 'app' => ['match_score' => 20, 'category_done' => 0, 'distance_m' => 2500, 'earliest_start_at' => $base->copy()->addHours(5)]],
    ];
    $apps = [];

    foreach ($rows as $name => $row) {
        $worker = A::worker(stats: $row['stats'], standing: $row['standing']);
        $apps[$name] = A::application($task, $worker, $row['app'])->ulid;
    }

    return ['task' => $task, 'apps' => $apps];
}

it('ranks the worked example Ben, Carla, Ella, Dodong on best_match, Dodong last for his band despite a score of 55', function () {
    $world = standingExample();

    $ulids = A::ulids(A::applicants($world['task']->poster, $world['task'], ['sort' => 'best_match']));

    expect($ulids)->toBe([$world['apps']['ben'], $world['apps']['carla'], $world['apps']['ella'], $world['apps']['dodong']]);
});

it('lists a band 1 worker after every band 2 worker, and band 0 after band 1, on every sort (:dataset)', function (string $sort) {
    $world = bandedApplicants();
    $apps = $world['apps'];

    $ulids = A::ulids(A::applicants($world['task']->poster, $world['task'], ['sort' => $sort]));

    expect($ulids)->toBe([$apps['b'], $apps['a'], $apps['c'], $apps['e'], $apps['d']]);
})->with(['best_match', 'nearest', 'earliest', 'rating', 'experience']);

it('does not order by the standing number inside a band', function () {
    $task = A::task(T::poster(0));
    $lowerStanding = A::application($task, A::worker(standing: 82), ['match_score' => 80]);
    $higherStanding = A::application($task, A::worker(standing: 100), ['match_score' => 60]);

    expect(A::ulids(A::applicants($task->poster, $task)))->toBe([$lowerStanding->ulid, $higherStanding->ulid]);
});

it('reads the band live: a penalty moves the worker down on the next request and a reward moves them back up', function () {
    $world = standingExample();
    $dodong = $world['workers']['dodong'];
    DB::table('user_stats')->where('user_id', $dodong->id)->update(['standing' => 80]);
    $order = fn () => A::ulids(A::applicants($world['task']->poster, $world['task']));
    expect($order())->toBe([$world['apps']['ben'], $world['apps']['dodong'], $world['apps']['carla'], $world['apps']['ella']]);

    DB::transaction(fn () => app(StandingService::class)->penalise($dodong->id, StandingReason::WorkerDropout));
    expect(A::standing($dodong))->toBe(70)
        ->and($order())->toBe([$world['apps']['ben'], $world['apps']['carla'], $world['apps']['ella'], $world['apps']['dodong']]);

    DB::transaction(fn () => app(StandingService::class)->reward($dodong->id));
    DB::transaction(fn () => app(StandingService::class)->reward($dodong->id));
    DB::transaction(fn () => app(StandingService::class)->reward($dodong->id));
    DB::transaction(fn () => app(StandingService::class)->reward($dodong->id));
    DB::transaction(fn () => app(StandingService::class)->reward($dodong->id));

    expect(A::standing($dodong))->toBe(80)
        ->and($order())->toBe([$world['apps']['ben'], $world['apps']['dodong'], $world['apps']['carla'], $world['apps']['ella']]);
});

it('shows neither a standing value nor a band, and leaves the stored match_score as it was', function () {
    $world = standingExample();
    $before = Application::query()->orderBy('id')->pluck('match_score')->all();

    $response = A::applicants($world['task']->poster, $world['task'])->assertOk();
    DB::transaction(fn () => app(StandingService::class)->penalise($world['workers']['ben']->id, StandingReason::WorkerDropout));
    $again = A::applicants($world['task']->poster, $world['task'])->assertOk();

    foreach ([$response, $again] as $r) {
        A::assertNoKeys($r->json(), A::FORBIDDEN_KEYS);
        // distance_band (owner, 2026-10-29) is the only band the poster may see.
        expect((string) $r->getContent())->not->toContain('standing')->not->toContain('"band"')
            ->and(str_replace('distance_band', '', (string) $r->getContent()))->not->toContain('band');
    }
    expect(Application::query()->orderBy('id')->pluck('match_score')->all())->toBe($before);
});

it('ranks by band under the filters too', function () {
    $world = bandedApplicants();
    $apps = $world['apps'];

    $ulids = A::ulids(A::applicants($world['task']->poster, $world['task'], ['min_rating' => 3, 'sort' => 'nearest']));

    expect($ulids)->toBe([$apps['b'], $apps['a'], $apps['c'], $apps['d']]);
});
