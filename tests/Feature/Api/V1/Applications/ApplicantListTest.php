<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskModeration;
use App\Enums\UserStatus;
use App\Models\Application;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;

/*
| The worked set of design/phase-5-plan.html section 6, every worker at standing
| 100 so the band changes nothing here (ApplicantStandingRankTest covers that).
| Carla gets a distance and a start time of her own so every sort has a full order.
*/

beforeEach(fn () => A::boot());

/**
 * @return array{task: Task, ben: User, dodong: User, carla: User, ella: User, apps: array<string, string>}
 */
function applicantWorld(): array
{
    $task = A::task(T::poster(0));
    $ben = A::worker(2, stats: ['rating_avg' => 4.8, 'rating_count' => 12, 'rating_sum' => 58, 'tasks_done' => 21]);
    $dodong = A::worker(stats: ['rating_avg' => 4.2, 'rating_count' => 5, 'rating_sum' => 21, 'tasks_done' => 9]);
    $carla = A::worker();
    $ella = A::worker(stats: ['rating_avg' => 3.9, 'rating_count' => 8, 'rating_sum' => 31, 'tasks_done' => 10]);
    $base = now()->startOfSecond();
    $apps = [
        'ben' => A::application($task, $ben, ['match_score' => 87, 'category_done' => 3, 'distance_m' => 600, 'earliest_start_at' => $base, 'created_at' => $base->copy()->subMinutes(30)]),
        'dodong' => A::application($task, $dodong, ['match_score' => 55, 'category_done' => 0, 'distance_m' => 4200, 'earliest_start_at' => $base->copy()->addDay(), 'created_at' => $base->copy()->subMinutes(20)]),
        'carla' => A::application($task, $carla, ['match_score' => 50, 'category_done' => 0, 'distance_m' => 2500, 'earliest_start_at' => $base->copy()->addHours(6), 'created_at' => $base->copy()->subMinutes(10)]),
        'ella' => A::application($task, $ella, ['match_score' => 41, 'category_done' => 1, 'distance_m' => null, 'earliest_start_at' => $base->copy()->addDays(2), 'created_at' => $base->copy()->subMinutes(5)]),
    ];

    return ['task' => $task, 'ben' => $ben, 'dodong' => $dodong, 'carla' => $carla, 'ella' => $ella, 'apps' => array_map(fn ($a) => $a->ulid, $apps)];
}

/**
 * @param  list<string>  $names
 * @return list<string>
 */
function applicantUlids(array $world, array $names): array
{
    return array_map(fn (string $name) => $world['apps'][$name], $names);
}

it('orders the set by each sort (:dataset)', function (string $sort, array $names) {
    $world = applicantWorld();

    $response = A::applicants($world['task']->poster, $world['task'], ['sort' => $sort]);

    expect(A::ulids($response))->toBe(applicantUlids($world, $names))
        ->and($response->json('meta.sort'))->toBe($sort);
})->with([
    'best_match' => ['best_match', ['ben', 'dodong', 'carla', 'ella']],
    'rating' => ['rating', ['ben', 'dodong', 'ella', 'carla']],
    'experience' => ['experience', ['ben', 'ella', 'dodong', 'carla']],
    'nearest, no distance last' => ['nearest', ['ben', 'carla', 'dodong', 'ella']],
    'earliest' => ['earliest', ['ben', 'carla', 'dodong', 'ella']],
]);

it('sorts by best_match when no sort is sent', function () {
    $world = applicantWorld();

    $response = A::applicants($world['task']->poster, $world['task']);

    expect(A::ulids($response))->toBe(applicantUlids($world, ['ben', 'dodong', 'carla', 'ella']))
        ->and($response->json('meta.sort'))->toBe('best_match');
});

it('breaks ties by created_at ascending, then by ulid (:dataset)', function (string $sort) {
    $task = A::task(T::poster(0));
    $same = ['match_score' => 70, 'category_done' => 2, 'distance_m' => 900, 'earliest_start_at' => now()->addHours(3)->startOfSecond()];
    $first = A::application($task, A::worker(), $same + ['created_at' => now()->subHour()]);
    $second = A::application($task, A::worker(), $same + ['created_at' => now()->subMinutes(30)]);
    $tiedAt = now()->subMinutes(10)->startOfSecond();
    $tied = [A::application($task, A::worker(), $same + ['created_at' => $tiedAt])->ulid, A::application($task, A::worker(), $same + ['created_at' => $tiedAt])->ulid];
    sort($tied);

    expect(A::ulids(A::applicants($task->poster, $task, ['sort' => $sort])))->toBe([$first->ulid, $second->ulid, ...$tied]);
})->with(['best_match', 'rating', 'experience', 'nearest', 'earliest']);

it('puts applications without a distance last on nearest, in created_at order', function () {
    $task = A::task(T::poster(0));
    $lateNull = A::application($task, A::worker(), ['distance_m' => null, 'created_at' => now()->subMinutes(5)]);
    $earlyNull = A::application($task, A::worker(), ['distance_m' => null, 'created_at' => now()->subMinutes(50)]);
    $far = A::application($task, A::worker(), ['distance_m' => 9000]);

    expect(A::ulids(A::applicants($task->poster, $task, ['sort' => 'nearest'])))->toBe([$far->ulid, $earlyNull->ulid, $lateNull->ulid]);
});

it('reads rating and tasks_done live from the worker, not from the application', function () {
    $world = applicantWorld();
    expect(A::ulids(A::applicants($world['task']->poster, $world['task'], ['sort' => 'rating']))[0])->toBe($world['apps']['ben']);

    DB::table('user_stats')->where('user_id', $world['ben']->id)->update(['rating_avg' => 3.0, 'rating_count' => 15, 'tasks_done' => 0]);
    DB::table('user_stats')->where('user_id', $world['carla']->id)->update(['rating_avg' => 5.0, 'rating_count' => 1, 'tasks_done' => 30]);

    $response = A::applicants($world['task']->poster, $world['task'], ['sort' => 'rating']);

    expect(A::ulids($response))->toBe(applicantUlids($world, ['carla', 'dodong', 'ella', 'ben']))
        ->and($response->json('data.0.worker.rating_avg'))->toBe('5.0')
        ->and($response->json('data.0.worker.tasks_done'))->toBe(30)
        ->and(A::ulids(A::applicants($world['task']->poster, $world['task'], ['sort' => 'experience'])))->toBe(applicantUlids($world, ['ben', 'ella', 'carla', 'dodong']));
});

it('keeps only ID-verified workers with verified_only', function () {
    $world = applicantWorld();

    $response = A::applicants($world['task']->poster, $world['task'], ['verified_only' => 1]);

    expect(A::ulids($response))->toBe(applicantUlids($world, ['ben']))
        ->and($response->json('data.0.worker.verified'))->toBeTrue()
        ->and($response->json('meta.count'))->toBe(1);
});

it('keeps only workers rated 4.0 or more with min_rating=4, dropping new workers', function () {
    $world = applicantWorld();

    expect(A::ulids(A::applicants($world['task']->poster, $world['task'], ['min_rating' => 4])))->toBe(applicantUlids($world, ['ben', 'dodong']))
        ->and(A::ulids(A::applicants($world['task']->poster, $world['task'], ['min_rating' => 5])))->toBe([])
        ->and(A::ulids(A::applicants($world['task']->poster, $world['task'], ['min_rating' => 1])))->toHaveCount(3);
});

it('combines verified_only and min_rating', function () {
    $world = applicantWorld();

    expect(A::ulids(A::applicants($world['task']->poster, $world['task'], ['verified_only' => 1, 'min_rating' => 5])))->toBe([]);
});

it('lists pending and accepted by default, adds not_selected with status=all, and never lists withdrawn, released or expired (:dataset)', function () {
    $task = A::task(T::poster(0));
    $made = [];

    foreach (['pending' => ApplicationStatus::Pending, 'accepted' => ApplicationStatus::Accepted, 'not_selected' => ApplicationStatus::NotSelected, 'withdrawn' => ApplicationStatus::Withdrawn, 'released' => ApplicationStatus::Released, 'expired' => ApplicationStatus::Expired] as $name => $status) {
        $made[$name] = A::application($task, A::worker(), ['status' => $status, 'match_score' => 50])->ulid;
    }

    expect(A::ulids(A::applicants($task->poster, $task)))->toEqualCanonicalizing([$made['pending'], $made['accepted']])
        ->and(A::ulids(A::applicants($task->poster, $task, ['status' => 'active'])))->toEqualCanonicalizing([$made['pending'], $made['accepted']])
        ->and(A::ulids(A::applicants($task->poster, $task, ['status' => 'all'])))->toEqualCanonicalizing([$made['pending'], $made['accepted'], $made['not_selected']]);
});

it('returns exactly the Applicant keys and worker block, with no private field', function () {
    $world = applicantWorld();

    $response = A::applicants($world['task']->poster, $world['task'])->assertOk();

    T::assertItemKeys($response, A::APPLICANT_KEYS);
    foreach ($response->json('data') as $item) {
        expect(array_keys($item['worker']))->toEqualCanonicalizing(A::APPLICANT_WORKER_KEYS);
    }
    A::assertNoKeys($response->json(), A::FORBIDDEN_KEYS);
    expect($response->getContent())->not->toContain($world['ben']->phone)->not->toContain('legal_name');
});

it('reports the distance band (owner, 2026-10-29), category_done, the star, question counts and the signed photo list', function () {
    $world = applicantWorld();
    $ben = Application::query()->where('ulid', $world['apps']['ben'])->firstOrFail();
    $ben->forceFill(['shortlisted' => true, 'poster_questions' => 1, 'worker_questions' => 2, 'note' => 'Kaya ko po.'])->save();

    $items = collect(A::applicants($world['task']->poster, $world['task'])->assertOk()->json('data'))->keyBy('ulid');

    $benItem = $items[$world['apps']['ben']];
    expect($benItem['distance_band'])->toBe('under_1_km')
        ->and($benItem['category_done'])->toBe(3)
        ->and($benItem['shortlisted'])->toBeTrue()
        ->and($benItem['poster_questions'])->toBe(1)
        ->and($benItem['worker_questions'])->toBe(2)
        ->and($benItem['max_questions'])->toBe(3)
        ->and($benItem['note'])->toBe('Kaya ko po.')
        ->and($benItem['photos'])->toBe([])
        ->and($benItem['status'])->toBe('pending')
        ->and($benItem['worker']['tasks_done'])->toBe(21)
        ->and($items[$world['apps']['ella']]['distance_band'])->toBeNull()
        ->and($items[$world['apps']['carla']]['distance_band'])->toBe('1_3_km')
        ->and($items[$world['apps']['dodong']]['distance_band'])->toBe('3_5_km');
    expect(A::applicants($world['task']->poster, $world['task'])->getContent())->not->toContain('distance_km')->not->toContain('distance_m');
});

it('returns the meta with the sort, the count, the shortlist count and the maximum', function () {
    $world = applicantWorld();
    Application::query()->where('ulid', $world['apps']['ben'])->update(['shortlisted' => true]);
    A::recount($world['task']);

    $response = A::applicants($world['task']->poster, $world['task'], ['sort' => 'nearest'])->assertOk();

    expect($response->json('meta'))->toEqual(['sort' => 'nearest', 'count' => 4, 'shortlist_count' => 1, 'max_shortlist' => 5])
        ->and(array_keys($response->json()))->toEqualCanonicalizing(['data', 'meta']);
});

it('returns an empty list for a task with no applicants', function () {
    $task = A::task(T::poster(0));

    $response = A::applicants($task->poster, $task)->assertOk();

    expect($response->json('data'))->toBe([])
        ->and($response->json('meta.count'))->toBe(0);
});

it('shows the poster the applicants of an assigned task, the accepted one included', function () {
    $worker = A::worker();
    [$task, $accepted] = A::assigned(T::poster(0), $worker, [], notSelected: 2);

    $response = A::applicants($task->poster, $task)->assertOk();

    expect(A::ulids($response))->toBe([$accepted->ulid])
        ->and($response->json('data.0.status'))->toBe('accepted')
        ->and(A::ulids(A::applicants($task->poster, $task, ['status' => 'all'])))->toHaveCount(3);
});

it('refuses an applicant and a stranger with 403 on an open task, and a stranger with 404 on a held one', function () {
    $world = applicantWorld();
    $held = A::task(T::poster(0), ['moderation' => TaskModeration::Held]);

    assertErrorShape(A::applicants($world['ben'], $world['task']), 403, 'FORBIDDEN');
    assertErrorShape(A::applicants(A::worker(), $world['task']), 403, 'FORBIDDEN');
    assertErrorShape(A::applicants(A::worker(), $held), 404, 'NOT_FOUND');
    assertErrorShape(A::applicants(A::worker(), '01JBF6Q2M8R4T6V8X0Z2B4D6F8'), 404, 'NOT_FOUND');
});

it('answers 404 to a stranger for an assigned task and 401 without a token', function () {
    [$task] = A::assigned(T::poster(0), A::worker());

    assertErrorShape(A::applicants(A::worker(), $task), 404, 'NOT_FOUND');
    A::guest()->getJson("/api/v1/tasks/{$task->ulid}/applications")->assertUnauthorized();
});

it('lets a suspended poster read the list', function () {
    $world = applicantWorld();
    $world['task']->poster->forceFill(['status' => UserStatus::Suspended])->save();

    A::applicants($world['task']->poster, $world['task'])->assertOk();
});

it('refuses a bad query with 422 (:dataset)', function (array $query, string $field) {
    $world = applicantWorld();

    AuthFixtures::assertValidationError(A::applicants($world['task']->poster, $world['task'], $query), $field);
})->with([
    'unknown sort' => [['sort' => 'cheapest'], 'sort'],
    'unknown status' => [['status' => 'everything'], 'status'],
    'min_rating 0' => [['min_rating' => 0], 'min_rating'],
    'min_rating 6' => [['min_rating' => 6], 'min_rating'],
    'min_rating text' => [['min_rating' => 'high'], 'min_rating'],
    'verified_only text' => [['verified_only' => 'maybe'], 'verified_only'],
]);

it('puts each distance in its band at the boundaries (:dataset)', function (?int $meters, ?string $band) {
    $task = A::task(T::poster(0));
    $application = A::application($task, A::worker(), ['distance_m' => $meters]);

    expect(A::show($task->poster, $application)->assertOk()->json('data.distance_band'))->toBe($band);
})->with([
    'no location' => [null, null],
    '0 m' => [0, 'under_1_km'],
    '999 m' => [999, 'under_1_km'],
    '1,000 m' => [1000, '1_3_km'],
    '2,999 m' => [2999, '1_3_km'],
    '3,000 m' => [3000, '3_5_km'],
    '4,999 m' => [4999, '3_5_km'],
    '5,000 m' => [5000, 'over_5_km'],
    '25 km' => [25000, 'over_5_km'],
]);

it('orders nearest by band only, so two applicants in one band keep the tie-break order', function () {
    $task = A::task(T::poster(0));
    $first = A::application($task, A::worker(), ['distance_m' => 900, 'created_at' => now()->subMinutes(30)]);
    $second = A::application($task, A::worker(), ['distance_m' => 100, 'created_at' => now()->subMinutes(10)]);
    $far = A::application($task, A::worker(), ['distance_m' => 1200, 'created_at' => now()->subHour()]);

    expect(A::ulids(A::applicants($task->poster, $task, ['sort' => 'nearest'])))->toBe([$first->ulid, $second->ulid, $far->ulid]);
});

it('reads verified_only as true or false, in words or digits (:dataset)', function (string $value, array $names) {
    $world = applicantWorld();

    expect(A::ulids(A::applicants($world['task']->poster, $world['task'], ['verified_only' => $value])))->toBe(applicantUlids($world, $names));
})->with([
    'true' => ['true', ['ben']],
    '1' => ['1', ['ben']],
    'false' => ['false', ['ben', 'dodong', 'carla', 'ella']],
    '0' => ['0', ['ben', 'dodong', 'carla', 'ella']],
]);
