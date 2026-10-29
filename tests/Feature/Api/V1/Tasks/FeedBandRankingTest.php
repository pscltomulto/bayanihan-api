<?php

use App\Enums\StandingReason;
use App\Models\Barangay;
use App\Models\Category;
use App\Queries\PageCursor;
use App\Services\StandingService;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;

/*
| The feed ranks by the poster's standing band first (2 good, 1 fair, 0 low),
| then by the chosen sort. The band is stored on the task and refreshed after a
| standing change commits. Cursors carry the band as their first key.
*/

beforeEach(fn () => T::bootApi('tasks.index', 'me.tasks.index', 'me.jobs.index'));

/**
 * @param  array<string, mixed>  $query
 * @return list<string>
 */
function bandFeed(array $query = []): array
{
    return array_column(T::get(T::viewer(), '/api/v1/tasks', $query)->assertOk()->json('data'), 'ulid');
}

/**
 * @return array<string, mixed>
 */
function bandHere(array $extra = []): array
{
    return ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG] + $extra;
}

/**
 * @param  array<string, mixed>  $query
 * @return list<list<string>>
 */
function bandWalk(array $query): array
{
    $pages = [];
    $cursor = null;
    $viewer = T::viewer();

    do {
        $response = T::get($viewer, '/api/v1/tasks', $query + ($cursor === null ? [] : ['cursor' => $cursor]))->assertOk();
        $pages[] = array_column($response->json('data'), 'ulid');
        $cursor = $response->json('meta.next_cursor');
    } while ($cursor !== null && count($pages) < 10);

    return $pages;
}

/**
 * The key list of a cursor, decrypted with the app key (lead decision, fix
 * round 1: cursors are encrypted so the band is not readable by the client).
 *
 * @return list<mixed>
 */
function bandCursorKeys(string $cursor): array
{
    return json_decode(Crypt::decryptString($cursor), true)['k'];
}

// --- order ------------------------------------------------------------------------------

it('lists band 2 before band 1 before band 0 newest first, whatever the age', function () {
    $poster = T::viewer();
    $oldGood = T::taskAt(0.5, 0, ['standing_band' => 2, 'created_at' => now()->subDays(5)], $poster);
    $newLow = T::taskAt(0.5, 0, ['standing_band' => 0, 'created_at' => now()->subMinute()], $poster);
    $midFair = T::taskAt(0.5, 0, ['standing_band' => 1, 'created_at' => now()->subHours(2)], $poster);
    $newGood = T::taskAt(0.5, 0, ['standing_band' => 2, 'created_at' => now()->subHours(1)], $poster);
    $oldFair = T::taskAt(0.5, 0, ['standing_band' => 1, 'created_at' => now()->subDays(1)], $poster);

    expect(bandFeed(['sort' => 'newest']))->toBe([$newGood->ulid, $oldGood->ulid, $midFair->ulid, $oldFair->ulid, $newLow->ulid])
        ->and(bandFeed())->toBe([$newGood->ulid, $oldGood->ulid, $midFair->ulid, $oldFair->ulid, $newLow->ulid]);
});

it('breaks a tie of band and created_at by ulid descending when newest', function () {
    $poster = T::viewer();
    $at = now()->subHour();
    $ulids = collect(range(1, 4))->map(fn () => T::taskAt(0.5, 0, ['standing_band' => 1, 'created_at' => $at], $poster)->ulid)->all();
    rsort($ulids);

    expect(bandFeed(['sort' => 'newest']))->toBe($ulids);
});

it('lists band first, then nearest, in the worked example of the plan', function () {
    $ana = T::viewer();
    $rico = T::viewer();
    $lito = T::viewer();
    $rizal = T::taskAt(1.1, 0, ['standing_band' => 2, 'created_at' => now()->subDay()], $ana);
    $bantayan = T::taskAt(4.0, 90, ['standing_band' => 2, 'created_at' => now()->subHours(2)], $ana);
    $piapi = T::taskAt(0.2, 180, ['standing_band' => 1, 'created_at' => now()->subMinutes(10)], $rico);
    $calindagan = T::taskAt(0.5, 270, ['standing_band' => 0, 'created_at' => now()->subHour()], $lito);

    expect(bandFeed(bandHere(['sort' => 'nearest', 'radius_km' => 5])))->toBe([$rizal->ulid, $bantayan->ulid, $piapi->ulid, $calindagan->ulid])
        ->and(bandFeed(['sort' => 'newest']))->toBe([$bantayan->ulid, $rizal->ulid, $piapi->ulid, $calindagan->ulid]);
});

it('lists a band 1 task 0.2 km away after a band 2 task 4 km away when nearest', function () {
    $poster = T::viewer();
    $close = T::taskAt(0.2, 0, ['standing_band' => 1], $poster);
    $far = T::taskAt(4.0, 90, ['standing_band' => 2], $poster);

    expect(bandFeed(bandHere(['sort' => 'nearest', 'radius_km' => 5])))->toBe([$far->ulid, $close->ulid]);
});

it('keeps nearest semantics inside a band, with equal distances ordered by ulid ascending', function () {
    $poster = T::viewer();
    $a = T::taskAt(1.0, 0, ['standing_band' => 1], $poster);
    $b = T::taskAt(1.0, 0, ['standing_band' => 1, 'approx_location' => $a->approx_location], $poster);
    $c = T::taskAt(0.4, 90, ['standing_band' => 1], $poster);
    $tied = [$a->ulid, $b->ulid];
    sort($tied);

    expect(bandFeed(bandHere(['sort' => 'nearest'])))->toBe([$c->ulid, ...$tied]);
});

it('ranks the viewer own tasks by band like everyone else', function () {
    $me = T::viewer();
    $mineLow = T::taskAt(0.3, 0, ['standing_band' => 0], $me);
    $otherGood = T::taskAt(2.0, 0, ['standing_band' => 2], T::viewer());

    $feed = array_column(T::get($me, '/api/v1/tasks', bandHere(['sort' => 'nearest']))->assertOk()->json('data'), 'ulid');

    expect($feed)->toBe([$otherGood->ulid, $mineLow->ulid]);
});

it('applies the band first order under the category and barangay filters', function () {
    $poster = T::viewer();
    $moving = Category::factory()->create(['key' => 'moving_help']);
    $piapi = Barangay::factory()->create(['key' => 'piapi']);
    $lowMoving = T::taskAt(0.5, 0, ['standing_band' => 0, 'category_id' => $moving->id, 'created_at' => now()->subMinute()], $poster);
    $goodMoving = T::taskAt(0.5, 0, ['standing_band' => 2, 'category_id' => $moving->id, 'created_at' => now()->subDays(2)], $poster);
    $lowPiapi = T::taskAt(0.5, 0, ['standing_band' => 0, 'barangay_id' => $piapi->id, 'created_at' => now()->subMinute()], $poster);
    $goodPiapi = T::taskAt(0.5, 0, ['standing_band' => 2, 'barangay_id' => $piapi->id, 'created_at' => now()->subDays(2)], $poster);

    expect(bandFeed(['sort' => 'newest', 'category' => 'moving_help']))->toBe([$goodMoving->ulid, $lowMoving->ulid])
        ->and(bandFeed(['sort' => 'newest', 'barangay' => 'piapi']))->toBe([$goodPiapi->ulid, $lowPiapi->ulid]);
});

// --- refresh after a standing change ----------------------------------------------------

it('lists the task in band 1 on the next request after its poster is penalised from 80 to 70', function () {
    $penalised = A::worker(standing: 80);
    $steady = A::worker(standing: 100);
    $older = A::task($steady, ['created_at' => now()->subDay()]);
    $newer = A::task($penalised, ['created_at' => now()->subMinute()]);
    expect(bandFeed(['sort' => 'newest']))->toBe([$newer->ulid, $older->ulid]);

    DB::transaction(fn () => app(StandingService::class)->penalise($penalised->id, StandingReason::WorkerDropout));

    expect(A::standing($penalised))->toBe(70)
        ->and(bandFeed(['sort' => 'newest']))->toBe([$older->ulid, $newer->ulid]);
});

it('lists the task in band 2 again when its poster is rewarded back to 80', function () {
    $poster = A::worker(standing: 78);
    $steady = A::worker();
    $older = A::task($steady, ['created_at' => now()->subDay()]);
    $newer = A::task($poster, ['created_at' => now()->subMinute()]);
    expect(bandFeed(['sort' => 'newest']))->toBe([$older->ulid, $newer->ulid]);

    DB::transaction(fn () => app(StandingService::class)->reward($poster->id));

    expect(bandFeed(['sort' => 'newest']))->toBe([$newer->ulid, $older->ulid]);
});

// --- paging across a band boundary ------------------------------------------------------

/**
 * Seven open tasks of three bands whose band order differs from distance and age order.
 *
 * @return list<array{ulid: string, band: int, km: float, age: int}>
 */
function bandWorld(): array
{
    $poster = T::viewer();
    $bands = [0, 2, 1, 2, 0, 1, 2];
    $world = [];

    foreach ($bands as $i => $band) {
        $km = 0.3 * ($i + 1);
        $task = T::taskAt($km, 0, ['standing_band' => $band, 'created_at' => now()->subMinutes($i + 1)], $poster);
        $world[] = ['ulid' => $task->ulid, 'band' => $band, 'km' => $km, 'age' => $i + 1];
    }

    return $world;
}

it('pages 7 tasks of 3 bands nearest first in pages of 2 with no gap or duplicate', function () {
    $world = bandWorld();
    usort($world, fn (array $a, array $b) => [$b['band'], $a['km']] <=> [$a['band'], $b['km']]);

    $pages = bandWalk(bandHere(['sort' => 'nearest', 'radius_km' => 5, 'per_page' => 2]));

    expect(array_map('count', $pages))->toBe([2, 2, 2, 1])
        ->and(array_merge(...$pages))->toBe(array_column($world, 'ulid'));
});

it('pages 7 tasks of 3 bands newest first in pages of 2 with no gap or duplicate', function () {
    $world = bandWorld();
    usort($world, fn (array $a, array $b) => [$b['band'], $a['age']] <=> [$a['band'], $b['age']]);

    $pages = bandWalk(['sort' => 'newest', 'per_page' => 2]);

    expect(array_map('count', $pages))->toBe([2, 2, 2, 1])
        ->and(array_merge(...$pages))->toBe(array_column($world, 'ulid'));
});

it('carries the band as the first key of the cursor, and the cursor that crosses a boundary holds the new band (:dataset)', function (array $query) {
    bandWorld();
    $viewer = T::viewer();

    $first = T::get($viewer, '/api/v1/tasks', $query + ['per_page' => 2])->assertOk();
    $second = T::get($viewer, '/api/v1/tasks', $query + ['per_page' => 2, 'cursor' => $first->json('meta.next_cursor')])->assertOk();
    $third = T::get($viewer, '/api/v1/tasks', $query + ['per_page' => 2, 'cursor' => $second->json('meta.next_cursor')])->assertOk();

    expect(count(bandCursorKeys($first->json('meta.next_cursor'))))->toBe(3)
        ->and((string) bandCursorKeys($first->json('meta.next_cursor'))[0])->toBe('2')
        ->and((string) bandCursorKeys($second->json('meta.next_cursor'))[0])->toBe('1')
        ->and((string) bandCursorKeys($third->json('meta.next_cursor'))[0])->toBe('0')
        ->and(bandCursorKeys($first->json('meta.next_cursor'))[2])->toBe($first->json('data.1.ulid'));
})->with([
    'newest' => [['sort' => 'newest']],
    'nearest' => [bandHere(['sort' => 'nearest', 'radius_km' => 5])],
]);

it('does not drop or repeat tasks of one band that share a distance across a page boundary', function () {
    $poster = T::viewer();
    $a = T::taskAt(1.0, 0, ['standing_band' => 1], $poster);
    $b = T::taskAt(1.0, 0, ['standing_band' => 1, 'approx_location' => $a->approx_location], $poster);
    $c = T::taskAt(1.0, 0, ['standing_band' => 1, 'approx_location' => $a->approx_location], $poster);
    $d = T::taskAt(3.0, 0, ['standing_band' => 2], $poster);

    $pages = bandWalk(bandHere(['sort' => 'nearest', 'per_page' => 1]));

    $all = array_merge(...$pages);
    expect($all)->toHaveCount(4)
        ->and($all[0])->toBe($d->ulid)
        ->and(array_slice($all, 1))->toEqualCanonicalizing([$a->ulid, $b->ulid, $c->ulid]);
});

// --- old and altered cursors ------------------------------------------------------------

it('refuses a Phase 4 two-key cursor of the old scopes with 422 on cursor (:dataset)', function (string $scope, array $query) {
    $task = T::taskAt(0.5);
    $old = PageCursor::encode($scope, null, ['120.5', $task->ulid]);

    AuthFixtures::assertValidationError(T::get(T::viewer(), '/api/v1/tasks', $query + ['cursor' => $old]), 'cursor');
})->with([
    'feed.newest' => ['feed.newest', ['sort' => 'newest']],
    'feed.nearest' => ['feed.nearest', bandHere(['sort' => 'nearest'])],
]);

it('refuses a two-key cursor even under the new scope (:dataset)', function (string $scope, array $query) {
    $task = T::taskAt(0.5);
    $twoKeys = PageCursor::encode($scope, null, ['120.5', $task->ulid]);

    AuthFixtures::assertValidationError(T::get(T::viewer(), '/api/v1/tasks', $query + ['cursor' => $twoKeys]), 'cursor');
})->with([
    'feed.newest.v2' => ['feed.newest.v2', ['sort' => 'newest']],
    'feed.nearest.v2' => ['feed.nearest.v2', bandHere(['sort' => 'nearest'])],
]);

it('refuses a three-key cursor signed under the old scope', function () {
    $task = T::taskAt(0.5);
    $cursor = PageCursor::encode('feed.newest', null, ['2', '2026-10-28 00:00:00', $task->ulid]);

    AuthFixtures::assertValidationError(T::get(T::viewer(), '/api/v1/tasks', ['sort' => 'newest', 'cursor' => $cursor]), 'cursor');
});

it('refuses a cursor whose band was changed without re-signing, and one moved to the other sort (:dataset)', function (array $query, array $other) {
    bandWorld();
    $viewer = T::viewer();
    $cursor = T::get($viewer, '/api/v1/tasks', $query + ['per_page' => 2])->assertOk()->json('meta.next_cursor');
    $payload = json_decode(Crypt::decryptString($cursor), true);
    $payload['k'][0] = '0';
    $forged = (new Encrypter(Encrypter::generateKey('aes-256-cbc'), 'aes-256-cbc'))->encryptString((string) json_encode($payload));

    AuthFixtures::assertValidationError(T::get($viewer, '/api/v1/tasks', $query + ['cursor' => $forged]), 'cursor');
    AuthFixtures::assertValidationError(T::get($viewer, '/api/v1/tasks', $other + ['cursor' => $cursor]), 'cursor');
})->with([
    'newest' => [['sort' => 'newest'], bandHere(['sort' => 'nearest'])],
    'nearest' => [bandHere(['sort' => 'nearest', 'radius_km' => 5]), ['sort' => 'newest']],
]);

it('keeps the cursors of my tasks and my jobs at two keys', function () {
    $viewer = T::viewer();
    foreach (range(1, 3) as $i) {
        T::task($viewer, ['created_at' => now()->subMinutes($i)]);
    }

    $cursor = T::get($viewer, '/api/v1/me/tasks', ['per_page' => 1])->assertOk()->json('meta.next_cursor');

    expect(count(bandCursorKeys($cursor)))->toBe(2);
});

it('does not let the client read the band or any key out of a feed cursor (:dataset)', function (array $query) {
    $world = bandWorld();
    $cursor = T::get(T::viewer(), '/api/v1/tasks', $query + ['per_page' => 2])->assertOk()->json('meta.next_cursor');
    $decoded = (string) base64_decode(strtr($cursor, '-_', '+/'));

    foreach ($world as $task) {
        expect($cursor)->not->toContain($task['ulid'])
            ->and($decoded)->not->toContain($task['ulid']);
    }
    expect($decoded)->not->toContain('"k"')
        ->and($decoded)->not->toContain('feed.');
})->with([
    'newest' => [['sort' => 'newest']],
    'nearest' => [bandHere(['sort' => 'nearest', 'radius_km' => 5])],
]);
