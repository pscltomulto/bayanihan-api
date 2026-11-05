<?php

use App\Enums\ApplicationStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;

/*
| Plan task 5: GET /users/{ulid}/ratings lists the visible ratings a user
| received, newest first, with the rater's public block and no task title,
| task ulid or category (Q14). Profiles, applicant cards and the rating sort
| and filter read only revealed ratings.
*/

beforeEach(fn () => R::boot('tasks.rating', 'users.ratings.index', 'users.show'));

/**
 * A worker who received $count visible ratings (5, 4, 3, ...) from different posters, oldest first.
 *
 * @return array{worker: User, raters: list<User>}
 */
function ratedWorker(int $count, bool $sameTime = false): array
{
    $worker = A::worker();
    $raters = [];

    for ($i = 0; $i < $count; $i++) {
        $poster = T::poster(1000);
        $poster->forceFill(['display_name' => "Rater {$i}"])->save();
        $task = R::completed($poster, $worker);
        R::rating($task, $poster, 5 - ($i % 5), visible: true, comment: "Comment {$i}", createdAt: $sameTime ? now()->startOfSecond() : now()->subMinutes($count - $i));
        $raters[] = $poster->fresh();
    }

    return ['worker' => $worker, 'raters' => $raters];
}

it('lists the visible ratings a user received, newest first, with exactly the public keys', function () {
    $r = ratedWorker(3);

    $response = R::userRatings(A::worker(), $r['worker'])->assertOk();

    $items = $response->json('data');
    expect($items)->toHaveCount(3)
        ->and(array_column($items, 'comment'))->toBe(['Comment 2', 'Comment 1', 'Comment 0'])
        ->and(array_column($items, 'stars'))->toBe([3, 4, 5])
        ->and(array_column($items, 'role_of_rated'))->toBe(['worker', 'worker', 'worker']);

    foreach ($items as $i => $item) {
        expect(array_keys($item))->toEqualCanonicalizing(R::PUBLIC_RATING_KEYS)
            ->and(array_keys($item['from']))->toEqualCanonicalizing(T::POSTER_BLOCK_KEYS)
            ->and($item['created_at'])->toMatch(AuthFixtures::ISO_Z);
    }

    expect($items[0]['from']['ulid'])->toBe($r['raters'][2]->ulid)
        ->and($items[0]['from']['display_name'])->toBe('Rater 2');
    A::assertNoKeys($response->json(), R::TRUST_FORBIDDEN_KEYS);
});

it('uses the rating ulid from the database', function () {
    $r = ratedWorker(1);

    expect(R::userRatings(A::worker(), $r['worker'])->json('data.0.ulid'))->toBe(DB::table('ratings')->value('ulid'));
});

it('never shows a hidden rating, not even to its author or to the rated user', function () {
    [$poster, $worker] = R::pair();
    $task = R::completed($poster, $worker);
    R::rating($task, $poster, 1, comment: 'Lihim na komento');

    foreach ([$poster, $worker, A::worker()] as $viewer) {
        $response = R::userRatings($viewer, $worker)->assertOk();
        expect($response->json('data'))->toBe([])
            ->and((string) $response->getContent())->not->toContain('Lihim');
    }
});

it('names no task: no title, task ulid or category in the list', function () {
    [$poster, $worker] = R::pair();
    $task = R::completed($poster, $worker);
    R::rating($task, $poster, 5, visible: true, comment: 'Salamat');

    $content = (string) R::userRatings(A::worker(), $worker)->assertOk()->getContent();

    expect($content)->not->toContain(R::TITLE)
        ->not->toContain($task->ulid)
        ->not->toContain('car_wash')
        ->not->toContain('Car wash');
});

it('lists ratings of the user as poster with role_of_rated poster', function () {
    [$poster, $worker] = R::pair();
    $task = R::completed($poster, $worker);
    R::rating($task, $worker, 4, visible: true);

    $item = R::userRatings(A::worker(), $poster)->assertOk()->json('data.0');

    expect($item['role_of_rated'])->toBe('poster')
        ->and($item['from']['ulid'])->toBe($worker->ulid);
});

it('pages 5 ratings with the same created_at 2 at a time without a gap or a duplicate', function () {
    $r = ratedWorker(5, sameTime: true);
    $viewer = A::worker();
    $seen = [];
    $cursor = null;
    $pages = 0;

    do {
        $response = R::userRatings($viewer, $r['worker'], array_filter(['per_page' => 2, 'cursor' => $cursor]))->assertOk();
        $seen = [...$seen, ...array_column($response->json('data'), 'ulid')];
        $cursor = $response->json('meta.next_cursor');
        $pages++;
    } while ($cursor !== null && $pages < 10);

    expect($pages)->toBe(3)
        ->and($seen)->toHaveCount(5)
        ->and(array_unique($seen))->toHaveCount(5)
        ->and($seen)->toEqualCanonicalizing(DB::table('ratings')->pluck('ulid')->all());
});

it('refuses another viewer\'s cursor and a tampered cursor with 422 on cursor', function () {
    $r = ratedWorker(3);
    $viewer = A::worker();
    $cursor = R::userRatings($viewer, $r['worker'], ['per_page' => 1])->assertOk()->json('meta.next_cursor');
    expect($cursor)->toBeString();

    AuthFixtures::assertValidationError(R::userRatings(A::worker(), $r['worker'], ['per_page' => 1, 'cursor' => $cursor]), 'cursor');
    AuthFixtures::assertValidationError(R::userRatings($viewer, $r['worker'], ['per_page' => 1, 'cursor' => substr($cursor, 0, -4).'AAAA']), 'cursor');
});

it('pages 20 by default and refuses per_page outside 1 to 50 (:dataset)', function (mixed $perPage) {
    $r = ratedWorker(1);

    AuthFixtures::assertValidationError(R::userRatings(A::worker(), $r['worker'], ['per_page' => $perPage]), 'per_page');
})->with([0, 51, 'all']);

it('returns 20 ratings on the first page by default', function () {
    $r = ratedWorker(21);

    $response = R::userRatings(A::worker(), $r['worker'])->assertOk();

    expect($response->json('data'))->toHaveCount(20)
        ->and($response->json('meta.next_cursor'))->toBeString();
});

it('answers 404 for an unknown user, a closed user and the platform account', function () {
    $closed = A::worker();
    $closed->forceFill(['status' => 'closed'])->save();
    $viewer = A::worker();

    assertErrorShape(R::userRatings($viewer, '01JBF6Q2M8R4T6V8X0Z2B4D6F8'), 404, 'NOT_FOUND');
    assertErrorShape(R::userRatings($viewer, $closed), 404, 'NOT_FOUND');
    assertErrorShape(R::userRatings($viewer, (string) User::query()->where('phone', config('bayanihan.platform_user_phone'))->value('ulid')), 404, 'NOT_FOUND');
});

it('needs a token', function () {
    $r = ratedWorker(1);

    assertErrorShape(A::guest()->getJson('/api/v1/users/'.$r['worker']->ulid.'/ratings'), 401, 'UNAUTHENTICATED');
});

it('shows the masked comment, never the raw number', function () {
    [$poster, $worker] = R::pair();
    $task = R::completed($poster, $worker);
    R::rate($poster, $task, 5, 'Tawag ka 09171234567')->assertCreated();
    R::rate($worker, $task, 5)->assertCreated();

    $response = R::userRatings(A::worker(), $worker)->assertOk();

    expect($response->json('data.0.comment'))->toBe('Tawag ka [number hidden]')
        ->and((string) $response->getContent())->not->toContain('09171234567');
});

// --- revealed ratings only, everywhere they are read ------------------------------

it('keeps GET /users/{ulid} at 0.0 and 0 until the rating is revealed', function () {
    [$poster, $worker] = R::pair();
    $task = R::completed($poster, $worker);
    $viewer = A::worker();

    R::rate($poster, $task, 5)->assertCreated();
    $hidden = T::get($viewer, '/api/v1/users/'.$worker->ulid)->assertOk();
    R::rate($worker, $task, 3)->assertCreated();
    $shown = T::get($viewer, '/api/v1/users/'.$worker->ulid)->assertOk();

    expect($hidden->json('data.rating_avg'))->toBe('0.0')
        ->and($hidden->json('data.rating_count'))->toBe(0)
        ->and($shown->json('data.rating_avg'))->toBe('5.0')
        ->and($shown->json('data.rating_count'))->toBe(1)
        ->and(T::get($viewer, '/api/v1/users/'.$poster->ulid)->json('data.rating_avg'))->toBe('3.0');
});

it('shows only revealed ratings on applicant cards and in the rating sort and min_rating filter', function () {
    [$poster, $worker] = R::pair();
    $hiddenWorker = A::worker();
    $done = R::completed($poster, $worker);
    R::rate($poster, $done, 5)->assertCreated();
    R::rate($worker, $done, 5)->assertCreated();
    $other = R::completed(T::poster(1000), $hiddenWorker);
    R::rate($other->poster, $other, 5)->assertCreated();

    $task = A::lockedTask(T::poster(1000));
    $applications = [
        A::application($task, $hiddenWorker, ['created_at' => now()->subMinutes(2)]),
        A::application($task, $worker, ['created_at' => now()->subMinute()]),
    ];
    $owner = $task->poster;

    $cards = collect(A::applicants($owner, $task)->assertOk()->json('data'))->keyBy('ulid');
    expect($cards[$applications[1]->ulid]['worker']['rating_avg'])->toBe('5.0')
        ->and($cards[$applications[1]->ulid]['worker']['rating_count'])->toBe(1)
        ->and($cards[$applications[0]->ulid]['worker']['rating_avg'])->toBe('0.0')
        ->and($cards[$applications[0]->ulid]['worker']['rating_count'])->toBe(0)
        ->and(A::ulids(A::applicants($owner, $task, ['sort' => 'rating']))[0])->toBe($applications[1]->ulid)
        ->and(A::ulids(A::applicants($owner, $task, ['min_rating' => 4])))->toBe([$applications[1]->ulid]);
});

it('does not count a revealed rating in another worker\'s or the rater\'s category stats', function () {
    [$poster, $worker] = R::pair();
    $task = R::completed($poster, $worker);
    R::rate($poster, $task, 4)->assertCreated();
    R::rate($worker, $task, 2)->assertCreated();

    expect(R::categoryRating($worker))->toBe(['sum' => 4, 'count' => 1])
        ->and(R::categoryRating($poster))->toBeIn([null, ['sum' => 0, 'count' => 0]])
        ->and(DB::table('user_category_stats')->where('rating_count', '>', 0)->count())->toBe(1);
});

it('keeps a not-selected applicant out of the task\'s ratings', function () {
    [$poster, $worker] = R::pair();
    $task = R::completed($poster, $worker);
    $applicant = A::worker();
    A::application($task, $applicant, ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()]);

    assertErrorShape(R::rate($applicant, $task, 1), 404, 'NOT_FOUND');
    expect(R::userRatings(A::worker(), $poster)->json('data'))->toBe([]);
});
