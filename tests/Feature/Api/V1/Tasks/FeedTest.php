<?php

use App\Enums\ModerationAction;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\ModerationWord;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::bootApi('tasks.index', 'tasks.store'));

/**
 * @param  array<string, mixed>  $query
 */
function feed(User $viewer, array $query = [])
{
    return T::get($viewer, '/api/v1/tasks', $query);
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function here(array $extra = []): array
{
    return ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG] + $extra;
}

/**
 * @return list<string>
 */
function ulids($response): array
{
    return array_column($response->assertOk()->json('data'), 'ulid');
}

// --- radius ---------------------------------------------------------------------

it('returns the tasks inside the radius for 1, 3, 5 and 10 km (:dataset)', function (int $radius, array $expectedKm) {
    $poster = T::viewer();
    $tasks = [
        '0.83' => T::taskAt(0.83, 0, [], $poster),
        '2.52' => T::taskAt(2.52, 90, [], $poster),
        '4.46' => T::taskAt(4.46, 180, [], $poster),
        '9.04' => T::taskAt(9.04, 270, [], $poster),
    ];

    $found = ulids(feed(T::viewer(), here(['radius_km' => $radius])));

    expect($found)->toEqualCanonicalizing(array_map(fn (string $km) => $tasks[$km]->ulid, $expectedKm));
})->with([
    '1 km' => [1, ['0.83']],
    '3 km' => [3, ['0.83', '2.52']],
    '5 km' => [5, ['0.83', '2.52', '4.46']],
    '10 km' => [10, ['0.83', '2.52', '4.46', '9.04']],
]);

it('uses a 5 km radius when a location is sent without radius_km', function () {
    $poster = T::viewer();
    $inside = T::taskAt(4.46, 0, [], $poster);
    T::taskAt(5.6, 0, [], $poster);

    expect(ulids(feed(T::viewer(), here())))->toBe([$inside->ulid]);
});

it('excludes a task inside the bounding box corner but outside the circle', function () {
    $poster = T::viewer();
    $inside = T::taskAt(2.9, 45, [], $poster);
    T::taskAt(3.5, 45, [], $poster);

    expect(ulids(feed(T::viewer(), here(['radius_km' => 3]))))->toBe([$inside->ulid]);
});

it('reports distance_km to the approximate point rounded to 0.1 km, and null without a location', function () {
    $poster = T::viewer();
    T::taskAt(0.83, 0, [], $poster);
    T::taskAt(2.52, 90, [], $poster);
    T::taskAt(4.46, 180, [], $poster);

    $with = feed(T::viewer(), here(['radius_km' => 5]))->assertOk()->json('data');
    $without = feed(T::viewer())->assertOk()->json('data');

    expect(array_column($with, 'distance_km'))->toEqualWithDelta([0.8, 2.5, 4.5], 0.0001)
        ->and(array_column($without, 'distance_km'))->toBe([null, null, null]);
});

// --- visibility -----------------------------------------------------------------

it('lists only open, clean, undeleted tasks that have not passed their deadline', function () {
    $poster = T::viewer();
    $visible = T::taskAt(0.5, 0, ['deadline_at' => now()->addMinutes(30)], $poster);
    T::taskAt(0.6, 0, ['moderation' => TaskModeration::Held], $poster);
    T::taskAt(0.6, 0, ['moderation' => TaskModeration::Hidden], $poster);
    T::taskAt(0.6, 0, ['status' => TaskStatus::Assigned, 'worker_id' => T::viewer()->id], $poster);
    T::taskAt(0.6, 0, ['status' => TaskStatus::InProgress, 'worker_id' => T::viewer()->id], $poster);
    T::taskAt(0.6, 0, ['status' => TaskStatus::Cancelled], $poster);
    T::taskAt(0.6, 0, ['status' => TaskStatus::Disputed, 'worker_id' => T::viewer()->id], $poster);
    T::taskAt(0.6, 0, ['deadline_at' => now()->subMinute()], $poster);
    T::taskAt(0.6, 0, [], $poster)->delete();

    expect(ulids(feed(T::viewer(), here())))->toBe([$visible->ulid])
        ->and(ulids(feed(T::viewer())))->toBe([$visible->ulid]);
});

it('keeps a task held by a review word out of the feed after it is posted through the API', function () {
    ModerationWord::factory()->create(['word' => 'suspectword', 'action' => ModerationAction::Review]);
    $poster = T::poster(1000);

    T::post($poster, T::payload(['title' => 'A suspectword task']))->assertCreated();
    $clean = T::post($poster, T::payload(['title' => 'A perfectly fine task']))->assertCreated();

    expect(ulids(feed(T::viewer())))->toBe([$clean->json('data.ulid')]);
});

it('shows a task to its own poster with is_mine true and to others with false', function () {
    $poster = T::viewer();
    $task = T::taskAt(0.5, 0, [], $poster);

    $mine = feed($poster)->assertOk()->json('data');
    $theirs = feed(T::viewer())->assertOk()->json('data');

    expect(array_column($mine, 'ulid'))->toBe([$task->ulid])
        ->and($mine[0]['is_mine'])->toBeTrue()
        ->and($theirs[0]['is_mine'])->toBeFalse();
});

it('serves a tier 0 user the feed', function () {
    T::taskAt(0.5);

    feed(T::poster(0, tier: 0), here())->assertOk();
});

// --- filters --------------------------------------------------------------------

it('filters by category key', function () {
    $poster = T::viewer();
    $other = Category::factory()->create(['key' => 'moving_help']);
    T::taskAt(0.5, 0, [], $poster);
    $moving = T::taskAt(0.6, 0, ['category_id' => $other->id], $poster);

    expect(ulids(feed(T::viewer(), ['category' => 'moving_help'])))->toBe([$moving->ulid]);
});

it('filters by barangay key', function () {
    $poster = T::viewer();
    $piapi = Barangay::factory()->create(['key' => 'piapi']);
    T::taskAt(0.5, 0, [], $poster);
    $inPiapi = T::taskAt(0.6, 0, ['barangay_id' => $piapi->id], $poster);

    expect(ulids(feed(T::viewer(), ['barangay' => 'piapi'])))->toBe([$inPiapi->ulid]);
});

it('filters by minimum points, inclusive', function () {
    $poster = T::viewer();
    T::taskAt(0.5, 0, ['points' => 100], $poster);
    $exact = T::taskAt(0.6, 0, ['points' => 300], $poster);
    $more = T::taskAt(0.7, 0, ['points' => 800], $poster);

    expect(ulids(feed(T::viewer(), here(['min_points' => 300]))))->toBe([$exact->ulid, $more->ulid]);
});

it('combines the radius with the category and points filters', function () {
    $poster = T::viewer();
    $moving = Category::factory()->create(['key' => 'moving_help']);
    $match = T::taskAt(0.9, 0, ['category_id' => $moving->id, 'points' => 500], $poster);
    T::taskAt(0.9, 0, ['category_id' => $moving->id, 'points' => 100], $poster);
    T::taskAt(0.9, 0, ['points' => 500], $poster);
    T::taskAt(3.0, 0, ['category_id' => $moving->id, 'points' => 500], $poster);

    expect(ulids(feed(T::viewer(), here(['radius_km' => 1, 'category' => 'moving_help', 'min_points' => 500]))))->toBe([$match->ulid]);
});

// --- sorting --------------------------------------------------------------------

it('sorts nearest first by ascending distance when a location is sent', function () {
    $poster = T::viewer();
    $far = T::taskAt(3.1, 0, ['created_at' => now()->subMinutes(1)], $poster);
    $near = T::taskAt(0.4, 90, ['created_at' => now()->subMinutes(3)], $poster);
    $mid = T::taskAt(1.7, 180, ['created_at' => now()->subMinutes(2)], $poster);

    expect(ulids(feed(T::viewer(), here(['sort' => 'nearest']))))->toBe([$near->ulid, $mid->ulid, $far->ulid])
        ->and(ulids(feed(T::viewer(), here())))->toBe([$near->ulid, $mid->ulid, $far->ulid]);
});

it('sorts newest first by descending created_at, with or without a location', function () {
    $poster = T::viewer();
    $old = T::taskAt(0.4, 0, ['created_at' => now()->subHours(3)], $poster);
    $new = T::taskAt(3.1, 0, ['created_at' => now()->subMinutes(5)], $poster);
    $mid = T::taskAt(1.7, 0, ['created_at' => now()->subHours(1)], $poster);

    expect(ulids(feed(T::viewer(), here(['sort' => 'newest']))))->toBe([$new->ulid, $mid->ulid, $old->ulid])
        ->and(ulids(feed(T::viewer())))->toBe([$new->ulid, $mid->ulid, $old->ulid])
        ->and(ulids(feed(T::viewer(), ['sort' => 'newest'])))->toBe([$new->ulid, $mid->ulid, $old->ulid]);
});

it('lists tasks anywhere when no location is sent', function () {
    $poster = T::viewer();
    $faraway = Task::factory()->create([
        'poster_id' => $poster->id, 'barangay_id' => T::barangay()->id, 'category_id' => T::category()->id,
        'approx_location' => new Point(9.9, 124.0, 4326),
    ]);

    expect(ulids(feed(T::viewer())))->toBe([$faraway->ulid]);
});

// --- shape and privacy ----------------------------------------------------------

it('returns exactly the TaskCard keys and never an exact pin, landmark or address', function () {
    $poster = T::viewer();
    $task = T::taskAt(0.5, 0, [], $poster);
    TaskPhoto::factory()->create(['task_id' => $task->id, 'path' => "tasks/{$task->ulid}/cover.jpg", 'sort' => 0]);
    TaskPhoto::factory()->create(['task_id' => $task->id, 'path' => "tasks/{$task->ulid}/second.jpg", 'sort' => 1]);

    $response = feed(T::viewer(), here())->assertOk();

    T::assertItemKeys($response, T::CARD_KEYS);
    T::assertNoExactPin($response);
    $card = $response->json('data.0');
    expect($card['cover_photo_url'])->toBe(Storage::disk('public')->url("tasks/{$task->ulid}/cover.jpg"))
        ->and($card['category'])->toBe(['key' => 'car_wash', 'label' => 'Car wash', 'icon' => 'local_car_wash'])
        ->and($card['barangay'])->toBe(['key' => 'daro', 'name' => 'Daro'])
        ->and(array_keys($card['approx_location']))->toEqualCanonicalizing(['lat', 'lng', 'radius_m'])
        ->and(array_keys($card['poster']))->toEqualCanonicalizing(T::POSTER_BLOCK_KEYS)
        ->and($card['created_at'])->toMatch(AuthFixtures::ISO_Z)
        ->and($card['deadline_at'])->toMatch(AuthFixtures::ISO_Z)
        ->and($card['cover_photo_url'])->not->toBeNull();
    expect(array_keys($response->json()))->toEqualCanonicalizing(['data', 'meta'])
        ->and($response->json('meta.per_page'))->toBe(20)
        ->and($response->json('meta.next_cursor'))->toBeNull();
});

it('has a null cover_photo_url when the task has no photos', function () {
    T::taskAt(0.5);

    expect(feed(T::viewer(), here())->json('data.0.cover_photo_url'))->toBeNull();
});

it('never reads task_locations while building the feed', function () {
    T::taskAt(0.5);
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements) {
        $statements[] = $query->sql;
    });

    feed(T::viewer(), here(['radius_km' => 3]))->assertOk();

    $feedSql = array_values(array_filter($statements, fn (string $sql) => str_contains($sql, 'from `tasks`')));
    expect($feedSql)->not->toBeEmpty()
        ->and(implode("\n", $statements))->not->toContain('task_locations');
});

// --- validation and limits ------------------------------------------------------

it('rejects a bad query with 422 VALIDATION_FAILED (:dataset)', function (array $query, string $field) {
    AuthFixtures::assertValidationError(feed(T::viewer(), $query), $field);
})->with([
    'radius without a location' => [['radius_km' => 3], 'lat'],
    'nearest without a location' => [['sort' => 'nearest'], 'lat'],
    'lat without lng' => [['lat' => 9.3], 'lng'],
    'lng without lat' => [['lng' => 123.3], 'lat'],
    'radius not in the list' => [['lat' => 9.3, 'lng' => 123.3, 'radius_km' => 2], 'radius_km'],
    'radius zero' => [['lat' => 9.3, 'lng' => 123.3, 'radius_km' => 0], 'radius_km'],
    'unknown sort' => [['sort' => 'cheapest'], 'sort'],
    'lat out of range' => [['lat' => 91, 'lng' => 123.3], 'lat'],
    'lng out of range' => [['lat' => 9.3, 'lng' => 181], 'lng'],
    'negative min points' => [['min_points' => -1], 'min_points'],
    'unknown category' => [['category' => 'no_such_category'], 'category'],
    'unknown barangay' => [['barangay' => 'no-such-barangay'], 'barangay'],
    'per_page zero' => [['per_page' => 0], 'per_page'],
    'per_page above 50' => [['per_page' => 51], 'per_page'],
]);

it('accepts per_page 1 and 50', function (int $perPage) {
    T::taskAt(0.5);

    expect(feed(T::viewer(), ['per_page' => $perPage])->assertOk()->json('meta.per_page'))->toBe($perPage);
})->with([1, 50]);

it('returns 20 tasks by default', function () {
    $poster = T::viewer();
    foreach (range(1, 21) as $i) {
        T::taskAt(0.5, 0, ['created_at' => now()->subMinutes($i)], $poster);
    }

    $response = feed(T::viewer())->assertOk();

    expect($response->json('data'))->toHaveCount(20)
        ->and($response->json('meta.next_cursor'))->not->toBeNull();
});

it('requires authentication', function () {
    $this->getJson('/api/v1/tasks')->assertUnauthorized();
});

it('throttles the feed to 120 requests per user per minute', function () {
    $viewer = T::viewer();

    foreach (range(1, 120) as $i) {
        expect(feed($viewer)->getStatusCode())->toBe(200);
    }

    AuthFixtures::assertThrottled(feed($viewer));
    feed(T::viewer())->assertOk();
});
