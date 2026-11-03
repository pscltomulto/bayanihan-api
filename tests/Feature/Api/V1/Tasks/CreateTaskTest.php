<?php

use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\LedgerEntry;
use App\Models\Setting;
use App\Models\Task;
use App\Models\TaskLocation;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => T::bootApi('tasks.store'));

function taskOf($response): Task
{
    return Task::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
}

// --- happy path -----------------------------------------------------------------

it('creates a task and returns exactly the poster view with the exact pin', function () {
    $poster = T::poster(1000);

    $response = T::post($poster, T::payload())->assertCreated();

    $data = $response->json('data');
    expect(array_keys($data))->toEqualCanonicalizing(T::TASK_KEYS)
        ->and($data['ulid'])->toMatch('/^[0-9a-z]{26}$/i')
        ->and($data['title'])->toBe('Hugas ng kotse sa Rizal Boulevard')
        ->and($data['category'])->toBe(['key' => 'car_wash', 'label' => 'Car wash', 'icon' => 'local_car_wash'])
        ->and($data['points'])->toBe(300)
        ->and($data['fee'])->toBe(15)
        ->and($data['worker_receives'])->toBe(285)
        ->and($data['barangay'])->toBe(['key' => 'daro', 'name' => 'Daro'])
        ->and($data['status'])->toBe('open')
        ->and($data['moderation'])->toBe('clean')
        ->and($data['applicant_count'])->toBe(0)
        ->and($data['applications_open'])->toBeTrue()
        ->and($data['photos'])->toBe([])
        ->and($data['my_role'])->toBe('poster')
        ->and($data['distance_km'])->toBeNull()
        ->and($data['cancel_reason'])->toBeNull()
        ->and($data['cancelled_at'])->toBeNull()
        ->and($data['deadline_at'])->toMatch(AuthFixtures::ISO_Z)
        ->and($data['created_at'])->toMatch(AuthFixtures::ISO_Z)
        ->and(array_keys($data['poster']))->toEqualCanonicalizing(T::POSTER_BLOCK_KEYS)
        ->and($data['poster']['ulid'])->toBe($poster->ulid)
        ->and($data['location']['lat'])->toEqualWithDelta(T::PIN_LAT, 0.000001)
        ->and($data['location']['lng'])->toEqualWithDelta(T::PIN_LNG, 0.000001)
        ->and($data['location']['landmark'])->toBe(T::LANDMARK)
        ->and($data['location']['address_text'])->toBe(T::ADDRESS)
        ->and($data['approx_location']['radius_m'])->toBe(350);
});

it('stores the task open at version 0 with its exact pin, owner and idempotency key', function () {
    $poster = T::poster(1000);

    $response = T::post($poster, T::payload(), 'my-create-key-01')->assertCreated();

    $task = taskOf($response);
    $location = TaskLocation::query()->findOrFail($task->id);
    expect($task->poster_id)->toBe($poster->id)
        ->and($task->status)->toBe(TaskStatus::Open)
        ->and($task->moderation)->toBe(TaskModeration::Clean)
        ->and($task->version)->toBe(0)
        ->and($task->worker_id)->toBeNull()
        ->and($task->barangay_id)->toBe(T::barangay()->id)
        ->and($task->category_id)->toBe(T::category()->id)
        ->and($task->getRawOriginal('create_key'))->toBe('my-create-key-01')
        ->and($location->location->latitude)->toEqualWithDelta(T::PIN_LAT, 0.000001)
        ->and($location->location->longitude)->toEqualWithDelta(T::PIN_LNG, 0.000001)
        ->and($location->landmark)->toBe(T::LANDMARK)
        ->and($location->address_text)->toBe(T::ADDRESS)
        ->and($location->hidden_at)->toBeNull();
});

it('never returns the idempotency key', function () {
    $response = T::post(T::poster(1000), T::payload(), 'visible-nowhere-01')->assertCreated();

    expect($response->getContent())->not->toContain('create_key')->not->toContain('visible-nowhere-01');
});

it('accepts a post without landmark, address and barangay', function () {
    $payload = T::payload();
    unset($payload['landmark'], $payload['address_text']);

    $data = T::post(T::poster(1000), $payload)->assertCreated()->json('data.location');

    expect($data['landmark'])->toBeNull()->and($data['address_text'])->toBeNull();
});

it('accepts manual as the location source', function () {
    $response = T::post(T::poster(1000), T::payload(['location_source' => 'manual']))->assertCreated();

    expect(taskOf($response)->location_source->value)->toBe('manual');
});

it('rejects an unauthenticated post with 401', function () {
    $this->postJson('/api/v1/tasks', T::payload(), ['Idempotency-Key' => 'key-0000001'])->assertUnauthorized();
});

// --- fee ------------------------------------------------------------------------

it('computes the fee as max(5%, 10) and the worker share from the points (:dataset)', function (int $points, int $fee) {
    $response = T::post(T::poster(1000), T::payload(['points' => $points]))->assertCreated();

    expect($response->json('data.fee'))->toBe($fee)
        ->and($response->json('data.worker_receives'))->toBe($points - $fee)
        ->and(taskOf($response)->fee)->toBe($fee);
})->with([
    '50 points hits the minimum' => [50, 10],
    '150 points hits the minimum' => [150, 10],
    '200 points is exactly the minimum' => [200, 10],
    '300 points' => [300, 15],
    '999 points rounds down' => [999, 49],
    '1000 points' => [1000, 50],
]);

it('reads the fee rate and minimum from the fees setting', function () {
    $fees = Setting::query()->findOrFail('fees');
    $fees->forceFill(['value' => ['rate_percent' => 10, 'min' => 20] + $fees->value])->save();
    Settings::flush();
    $poster = T::poster(1000);

    $high = T::post($poster, T::payload(['points' => 300]))->assertCreated();
    $low = T::post($poster, T::payload(['points' => 100]))->assertCreated();

    expect($high->json('data.fee'))->toBe(30)
        ->and($low->json('data.fee'))->toBe(20);
});

// --- ledger ---------------------------------------------------------------------

it('locks the points in one balanced escrow_lock group keyed lock:task:{id}:1 and :2', function () {
    $poster = T::poster(1000);
    $before = W::state()['rows'];

    $task = taskOf(T::post($poster, T::payload(['points' => 300]))->assertCreated());

    $rows = LedgerEntry::query()->where('task_id', $task->id)->orderBy('id')->get();
    expect(LedgerEntry::query()->count())->toBe($before + 2)
        ->and($rows)->toHaveCount(2)
        ->and($rows->pluck('type')->map->value->unique()->all())->toBe(['escrow_lock'])
        ->and($rows->pluck('group_ulid')->unique())->toHaveCount(1)
        ->and((int) $rows->sum('amount'))->toBe(0)
        ->and($rows->pluck('idempotency_key')->all())->toBe(["lock:task:{$task->id}:1", "lock:task:{$task->id}:2"])
        ->and(T::ledgerLegs($task, 'escrow_lock'))->toBe([[$poster->id, 'available', -300], [$poster->id, 'locked', 300]]);
});

it('moves the points from available to locked and keeps ledger:check clean', function () {
    $poster = T::poster(1000);

    T::post($poster, T::payload(['points' => 300]))->assertCreated();

    $wallet = W::wallet($poster);
    expect($wallet->available)->toBe(700)->and($wallet->locked)->toBe(300);
    $this->artisan('ledger:check')->assertExitCode(0);
});

it('lets a poster with exactly the points post, leaving zero available', function () {
    $poster = T::poster(300);

    T::post($poster, T::payload(['points' => 300]))->assertCreated();

    expect(W::wallet($poster)->available)->toBe(0)->and(W::wallet($poster)->locked)->toBe(300);
});

it('leaves no task, pin or ledger row when the available points are too low', function () {
    $poster = T::poster(299);
    $before = W::state();

    assertErrorShape(T::post($poster, T::payload(['points' => 300])), 409, 'INSUFFICIENT_POINTS');

    expect(Task::query()->count())->toBe(0)
        ->and(TaskLocation::query()->count())->toBe(0)
        ->and(W::state())->toBe($before);
});

// --- server-derived values ------------------------------------------------------

it('ignores client-sent fee, status, poster, moderation, barangay_id, worker and version', function () {
    $poster = T::poster(1000);
    $other = T::viewer();

    $response = T::post($poster, T::payload([
        'fee' => 1, 'status' => 'completed', 'poster_id' => $other->id, 'moderation' => 'held',
        'barangay_id' => 999999, 'worker_id' => $other->id, 'version' => 7, 'create_key' => 'client-chosen',
        'applicant_count' => 12, 'applications_open' => false,
    ]), 'header-key-0001')->assertCreated();

    $task = taskOf($response);
    expect($task->fee)->toBe(15)
        ->and($task->status)->toBe(TaskStatus::Open)
        ->and($task->poster_id)->toBe($poster->id)
        ->and($task->moderation)->toBe(TaskModeration::Clean)
        ->and($task->barangay_id)->toBe(T::barangay()->id)
        ->and($task->worker_id)->toBeNull()
        ->and($task->version)->toBe(0)
        ->and($task->applicant_count)->toBe(0)
        ->and($task->applications_open)->toBeTrue()
        ->and($task->getRawOriginal('create_key'))->toBe('header-key-0001');
});

it('rejects an inactive or unknown category', function (string $key) {
    Category::factory()->create(['key' => 'retired_cat', 'active' => false]);

    AuthFixtures::assertValidationError(T::post(T::poster(1000), T::payload(['category' => $key])), 'category');
    expect(Task::query()->count())->toBe(0);
})->with(['inactive' => 'retired_cat', 'unknown' => 'no_such_category']);

// --- approximate location -------------------------------------------------------

it('stores an approximate point 100 to 300 m from the exact pin and never the pin itself', function () {
    $poster = T::poster(1000);

    foreach (range(1, 5) as $i) {
        $task = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());
        $offset = T::approxOffsetMeters($task);

        expect($offset)->toBeGreaterThanOrEqual(100)->toBeLessThanOrEqual(300);
    }
});

it('returns the stored approximate point, not the pin, in the response', function () {
    $response = T::post(T::poster(1000), T::payload())->assertCreated();

    $approx = $response->json('data.approx_location');
    $stored = taskOf($response)->approx_location;
    expect($approx['lat'])->toEqualWithDelta($stored->latitude, 0.00001)
        ->and($approx['lng'])->toEqualWithDelta($stored->longitude, 0.00001)
        ->and(T::haversine($approx['lat'], $approx['lng'], T::PIN_LAT, T::PIN_LNG))->toBeGreaterThanOrEqual(99.0);
});

// The public point is fixed per poster and location (owner decision, decision 0004),
// so averaging many tasks of one poster at one place reveals nothing new.

/**
 * @return array{0: float, 1: float}
 */
function approxOf(Task $task): array
{
    return [$task->approx_location->latitude, $task->approx_location->longitude];
}

it('gives a second task of the same poster at the same pin the same public point', function () {
    $poster = T::poster(1000);

    $a = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());
    $b = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());
    $c = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());

    expect(approxOf($b))->toBe(approxOf($a))
        ->and(approxOf($c))->toBe(approxOf($a));
});

it('reuses the public point for a pin within 50 m of an earlier task of the poster', function () {
    $poster = T::poster(1000);
    $earlier = T::task($poster);
    [$lat, $lng] = T::destination(T::PIN_LAT, T::PIN_LNG, 40, 135);

    $task = taskOf(T::post($poster, T::payload(['points' => 50, 'lat' => $lat, 'lng' => $lng]))->assertCreated());

    expect(approxOf($task))->toBe(approxOf($earlier));
});

it('draws a new public point for a pin more than 50 m from every earlier task of the poster', function () {
    $poster = T::poster(1000);
    $earlier = T::task($poster);
    [$lat, $lng] = T::destination(T::PIN_LAT, T::PIN_LNG, 60, 135);

    $task = taskOf(T::post($poster, T::payload(['points' => 50, 'lat' => $lat, 'lng' => $lng]))->assertCreated());

    expect(approxOf($task))->not->toBe(approxOf($earlier))
        ->and(T::approxOffsetMeters($task))->toBeGreaterThanOrEqual(100)->toBeLessThanOrEqual(300);
});

it('gives another poster at the same pin an independent public point', function () {
    $earlier = T::task(T::poster(0));

    $task = taskOf(T::post(T::poster(1000), T::payload(['points' => 50]))->assertCreated());

    expect(approxOf($task))->not->toBe(approxOf($earlier))
        ->and(T::approxOffsetMeters($task))->toBeGreaterThanOrEqual(100)->toBeLessThanOrEqual(300);
});

it('reuses the public point of a cancelled or soft-deleted earlier task (:dataset)', function (string $state) {
    $poster = T::poster(1000);
    $earlier = T::task($poster, $state === 'cancelled' ? ['status' => TaskStatus::Cancelled] : []);
    if ($state === 'soft-deleted') {
        $earlier->delete();
    }

    $task = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());

    expect(approxOf($task))->toBe(approxOf($earlier));
})->with(['cancelled', 'soft-deleted']);

it('reuses the public point of the nearest anchor when two anchors are within 50 m', function () {
    $poster = T::poster(1000);
    [$westLat, $westLng] = T::destination(T::PIN_LAT, T::PIN_LNG, 30, 270);
    [$eastLat, $eastLng] = T::destination(T::PIN_LAT, T::PIN_LNG, 10, 90);
    $west = T::task($poster, ['approx_location' => new Point(T::PIN_LAT - 0.002, T::PIN_LNG + 0.002, 4326)], ['location' => new Point($westLat, $westLng, 4326)]);
    $east = T::task($poster, [], ['location' => new Point($eastLat, $eastLng, 4326)]);
    T::task($poster, ['approx_location' => new Point(T::PIN_LAT + 0.0021, T::PIN_LNG + 0.0021, 4326)], ['location' => new Point($westLat, $westLng, 4326)]);

    $task = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());

    expect(approxOf($task))->toBe(approxOf($east))
        ->and(approxOf($task))->not->toBe(approxOf($west));
});

it('reuses the newer of two anchors at the same pin', function () {
    $poster = T::poster(1000);
    T::task($poster, ['approx_location' => new Point(T::PIN_LAT - 0.002, T::PIN_LNG + 0.002, 4326)]);
    $newer = T::task($poster, ['approx_location' => new Point(T::PIN_LAT + 0.0021, T::PIN_LNG + 0.0021, 4326)]);

    $task = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());

    expect(approxOf($task))->toBe(approxOf($newer));
});

it('marks a freshly drawn point as an anchor and a reused one as not', function () {
    $poster = T::poster(1000);

    $first = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());
    $second = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());

    expect($first->approx_anchor)->toBeTrue()
        ->and($second->approx_anchor)->toBeFalse();
});

it('starts a new public point once a chain of 45 m hops leaves the anchor\'s 50 m', function () {
    $poster = T::poster(1000);
    [$lat1, $lng1] = T::destination(T::PIN_LAT, T::PIN_LNG, 45, 0);
    [$lat2, $lng2] = T::destination($lat1, $lng1, 45, 0);

    $anchor = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());
    $hop1 = taskOf(T::post($poster, T::payload(['points' => 50, 'lat' => $lat1, 'lng' => $lng1]))->assertCreated());
    $hop2 = taskOf(T::post($poster, T::payload(['points' => 50, 'lat' => $lat2, 'lng' => $lng2]))->assertCreated());

    expect(approxOf($hop1))->toBe(approxOf($anchor))
        ->and($hop1->approx_anchor)->toBeFalse()
        ->and(approxOf($hop2))->not->toBe(approxOf($anchor))
        ->and($hop2->approx_anchor)->toBeTrue()
        ->and(T::approxOffsetMeters($hop2))->toBeGreaterThanOrEqual(100)->toBeLessThanOrEqual(300);
});

it('reuses the anchor point even when the new pin lies on one of its axes', function () {
    $poster = T::poster(1000);
    $anchor = T::task($poster, ['approx_location' => new Point(T::PIN_LAT + 0.0003, T::PIN_LNG - 0.0025, 4326)]);

    $task = taskOf(T::post($poster, T::payload(['points' => 50, 'lat' => T::PIN_LAT + 0.0003]))->assertCreated());

    expect(approxOf($task))->toBe(approxOf($anchor))
        ->and($task->approx_anchor)->toBeFalse();
});

it('never matches a reused (non-anchor) task as an anchor', function () {
    $poster = T::poster(1000);
    $reused = T::task($poster, ['approx_anchor' => false]);

    $task = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());

    expect(approxOf($task))->not->toBe(approxOf($reused))
        ->and($task->approx_anchor)->toBeTrue()
        ->and(T::approxOffsetMeters($task))->toBeGreaterThanOrEqual(100)->toBeLessThanOrEqual(300);
});

it('uses the nearest barangay when the anchor\'s barangay is no longer active', function () {
    $poster = T::poster(1000);
    [$lat, $lng] = T::destination(T::SEARCH_LAT, T::SEARCH_LNG, 1000, 90);
    $piapi = Barangay::factory()->create(['key' => 'piapi', 'center' => new Point($lat, $lng, 4326), 'radius_m' => 800]);
    $anchor = T::task($poster, ['barangay_id' => $piapi->id]);
    $piapi->forceFill(['active' => false])->save();

    $task = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());

    expect($task->barangay_id)->toBe(T::barangay()->id)
        ->and(approxOf($task))->toBe(approxOf($anchor));
});

it('uses the nearest barangay when the anchor\'s barangay no longer reaches the new pin', function () {
    $poster = T::poster(1000);
    [$lat, $lng] = T::destination(T::SEARCH_LAT, T::SEARCH_LNG, 1000, 90);
    $piapi = Barangay::factory()->create(['key' => 'piapi', 'center' => new Point($lat, $lng, 4326), 'radius_m' => 800]);
    $anchor = T::task($poster, ['barangay_id' => $piapi->id]);
    $piapi->forceFill(['radius_m' => 100])->save();

    $task = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());

    expect($task->barangay_id)->toBe(T::barangay()->id)
        ->and(approxOf($task))->toBe(approxOf($anchor));
});

it('keeps the barangay of the reused task unless the poster picks another valid one', function () {
    $poster = T::poster(1000);
    [$lat, $lng] = T::destination(T::SEARCH_LAT, T::SEARCH_LNG, 1000, 90);
    $piapi = Barangay::factory()->create(['key' => 'piapi', 'name' => 'Piapi', 'center' => new Point($lat, $lng, 4326), 'radius_m' => 800]);
    $earlier = T::task($poster, ['barangay_id' => $piapi->id]);

    $kept = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());
    $overridden = taskOf(T::post($poster, T::payload(['points' => 50, 'barangay' => 'daro']))->assertCreated());

    expect($kept->barangay_id)->toBe($earlier->barangay_id)
        ->and($overridden->barangay_id)->toBe(T::barangay()->id)
        ->and(approxOf($overridden))->toBe(approxOf($earlier));
});

it('reads the offset range from the location setting', function () {
    $location = Setting::query()->findOrFail('location');
    $location->forceFill(['value' => ['approx_offset_min_m' => 150, 'approx_offset_max_m' => 160] + $location->value])->save();
    Settings::flush();
    $poster = T::poster(1000);

    foreach (range(1, 3) as $i) {
        $task = taskOf(T::post($poster, T::payload(['points' => 50]))->assertCreated());

        expect(T::approxOffsetMeters($task))->toBeGreaterThanOrEqual(149.5)->toBeLessThanOrEqual(160.5);
    }
});

// --- barangay -------------------------------------------------------------------

it('fills the barangay from the nearest active center', function () {
    [$lat, $lng] = T::destination(T::PIN_LAT, T::PIN_LNG, 60, 90);
    $nearer = Barangay::factory()->create(['key' => 'piapi', 'name' => 'Piapi', 'center' => new Point($lat, $lng, 4326)]);

    $response = T::post(T::poster(1000), T::payload())->assertCreated();

    expect(taskOf($response)->barangay_id)->toBe($nearer->id)
        ->and($response->json('data.barangay'))->toBe(['key' => 'piapi', 'name' => 'Piapi']);
});

it('skips an inactive barangay when filling the barangay', function () {
    [$lat, $lng] = T::destination(T::PIN_LAT, T::PIN_LNG, 60, 90);
    Barangay::factory()->create(['key' => 'piapi', 'center' => new Point($lat, $lng, 4326), 'active' => false]);

    $response = T::post(T::poster(1000), T::payload())->assertCreated();

    expect($response->json('data.barangay.key'))->toBe('daro');
});

it('accepts a barangay override when it is active and the pin is within its radius', function () {
    [$lat, $lng] = T::destination(T::SEARCH_LAT, T::SEARCH_LNG, 1000, 90);
    Barangay::factory()->create(['key' => 'piapi', 'name' => 'Piapi', 'center' => new Point($lat, $lng, 4326), 'radius_m' => 800]);

    $response = T::post(T::poster(1000), T::payload(['barangay' => 'piapi']))->assertCreated();

    expect($response->json('data.barangay.key'))->toBe('piapi');
});

it('falls back to the nearest barangay when the override is inactive, too far or unknown', function (string $key) {
    [$lat, $lng] = T::destination(T::SEARCH_LAT, T::SEARCH_LNG, 3000, 90);
    Barangay::factory()->create(['key' => 'far-away', 'center' => new Point($lat, $lng, 4326), 'radius_m' => 800]);
    Barangay::factory()->create(['key' => 'switched-off', 'center' => new Point(T::SEARCH_LAT, T::SEARCH_LNG + 0.005, 4326), 'active' => false]);

    $response = T::post(T::poster(1000), T::payload(['barangay' => $key]))->assertCreated();

    expect($response->json('data.barangay.key'))->toBe('daro');
})->with(['too far' => 'far-away', 'inactive' => 'switched-off', 'unknown' => 'nowhere']);

// --- idempotency ----------------------------------------------------------------

it('returns the same task with 200 for the same key and payload and writes nothing more', function () {
    $poster = T::poster(1000);
    $first = T::post($poster, T::payload(['deadline_at' => T::deadline(2)]), 'retry-key-0001')->assertCreated();
    $rows = LedgerEntry::query()->count();

    $second = T::post($poster, T::payload(['deadline_at' => T::deadline(2)]), 'retry-key-0001')->assertOk();

    expect($second->json('data.ulid'))->toBe($first->json('data.ulid'))
        ->and(array_keys($second->json('data')))->toEqualCanonicalizing(T::TASK_KEYS)
        ->and(Task::query()->count())->toBe(1)
        ->and(TaskLocation::query()->count())->toBe(1)
        ->and(LedgerEntry::query()->count())->toBe($rows)
        ->and(T::ledgerGroups(taskOf($first), 'escrow_lock'))->toBe(1)
        ->and(W::wallet($poster)->locked)->toBe(300)
        ->and(W::wallet($poster)->available)->toBe(700);
});

it('refuses the same key with different values as 409 IDEMPOTENCY_CONFLICT (:dataset)', function (array|Closure $changes) {
    $changes = $changes instanceof Closure ? $changes() : $changes;
    $poster = T::poster(1000);
    Category::factory()->create(['key' => 'moving_help']);
    $base = T::payload(['deadline_at' => T::deadline(2)]);
    T::post($poster, $base, 'retry-key-0002')->assertCreated();
    $before = W::state();

    assertErrorShape(T::post($poster, $changes + $base, 'retry-key-0002'), 409, 'IDEMPOTENCY_CONFLICT');

    expect(Task::query()->count())->toBe(1)->and(W::state())->toBe($before);
})->with([
    'points' => [['points' => 301]],
    'title' => [['title' => 'Ibang title ito po']],
    'category' => [['category' => 'moving_help']],
    'deadline' => [fn () => ['deadline_at' => T::deadline(3)]],
]);

it('keeps idempotency keys separate between posters', function () {
    $ana = T::poster(1000);
    $ben = T::poster(1000);

    $a = T::post($ana, T::payload(), 'shared-key-001')->assertCreated();
    $b = T::post($ben, T::payload(), 'shared-key-001')->assertCreated();

    expect($a->json('data.ulid'))->not->toBe($b->json('data.ulid'))
        ->and(Task::query()->count())->toBe(2);
});

it('requires a well-formed Idempotency-Key header (:dataset)', function (?string $key) {
    app('auth')->forgetGuards();
    $poster = T::poster(1000);
    $headers = $key === null ? [] : ['Idempotency-Key' => $key];

    $response = $this->withToken(AuthFixtures::token($poster))->postJson('/api/v1/tasks', T::payload(), $headers);

    assertErrorShape($response, 422, 'VALIDATION_FAILED');
    expect(Task::query()->count())->toBe(0);
})->with([
    'missing' => [null],
    'too short' => ['abc1234'],
    'bad characters' => ['bad key with spaces!'],
    'too long' => [str_repeat('a', 65)],
]);

it('accepts an Idempotency-Key of 8 and of 64 characters', function (string $key) {
    T::post(T::poster(1000), T::payload(), $key)->assertCreated();
})->with(['8' => [str_repeat('a', 8)], '64' => [str_repeat('Z', 64)], 'dashes and underscores' => ['6f1c2a9e-3b7d_4e0a']]);

// --- request shape --------------------------------------------------------------

it('rejects an invalid field with 422 on that field (:dataset)', function (string $field, mixed $value) {
    $response = T::post(T::poster(1000), T::payload([$field => $value]));

    AuthFixtures::assertValidationError($response, $field);
    expect(Task::query()->count())->toBe(0);
})->with([
    'title too short' => ['title', 'abcd'],
    'title too long' => ['title', str_repeat('a', 61)],
    'description too short' => ['description', str_repeat('a', 19)],
    'description too long' => ['description', str_repeat('a', 1001)],
    'points not an integer' => ['points', 300.5],
    'points a word' => ['points', 'lots'],
    'points below the minimum' => ['points', 49],
    'points zero' => ['points', 0],
    'points negative' => ['points', -300],
    'lat above 90' => ['lat', 90.5],
    'lat below -90' => ['lat', -90.5],
    'lng above 180' => ['lng', 180.5],
    'lng below -180' => ['lng', -180.5],
    'unknown location source' => ['location_source', 'telepathy'],
    'landmark too long' => ['landmark', str_repeat('a', 121)],
    'address too long' => ['address_text', str_repeat('a', 201)],
    'deadline not a date' => ['deadline_at', 'next week'],
]);

it('requires every mandatory field (:dataset)', function (string $field) {
    $payload = T::payload();
    unset($payload[$field]);

    AuthFixtures::assertValidationError(T::post(T::poster(1000), $payload), $field);
})->with(['title', 'description', 'category', 'points', 'deadline_at', 'lat', 'lng', 'location_source']);

it('accepts the boundary lengths of title and description', function () {
    $poster = T::poster(1000);

    T::post($poster, T::payload(['title' => str_repeat('a', 5), 'description' => str_repeat('b', 20), 'points' => 50]))->assertCreated();
    T::post($poster, T::payload(['title' => str_repeat('a', 60), 'description' => str_repeat('b', 1000), 'points' => 50, 'landmark' => str_repeat('c', 120), 'address_text' => str_repeat('d', 200)]))->assertCreated();
});

// --- Phase 6: the poster's proof photo choice and tasks_posted (plan task 3) -----------

it('stores proof_photos_required false when the app omits it (owner Q1)', function () {
    $response = T::post(T::poster(1000), T::payload())->assertCreated();

    expect($response->json('data.proof_photos_required'))->toBeFalse()
        ->and(taskOf($response)->fresh()->proof_photos_required)->toBeFalse();
});

it('stores the poster choice of proof photos (:dataset)', function (mixed $sent, bool $stored) {
    $response = T::post(T::poster(1000), T::payload(['proof_photos_required' => $sent]))->assertCreated();

    expect($response->json('data.proof_photos_required'))->toBe($stored)
        ->and(taskOf($response)->fresh()->proof_photos_required)->toBe($stored);
})->with([
    'true' => [true, true],
    'false' => [false, false],
    '1' => [1, true],
    '0' => [0, false],
]);

it('refuses a proof_photos_required that is not a boolean with 422 (:dataset)', function (mixed $value) {
    $poster = T::poster(1000);

    AuthFixtures::assertValidationError(T::post($poster, T::payload(['proof_photos_required' => $value])), 'proof_photos_required');
    expect(Task::query()->count())->toBe(0);
})->with(['"no"' => 'no', '2' => 2, 'a list' => [[true]]]);

it('returns the original proof_photos_required on a replay with the same Idempotency-Key', function () {
    $poster = T::poster(1000);
    T::post($poster, T::payload(['proof_photos_required' => true, 'deadline_at' => T::deadline(2)]), 'proof-choice-0001')->assertCreated();

    $replay = T::post($poster, T::payload(['proof_photos_required' => true, 'deadline_at' => T::deadline(2)]), 'proof-choice-0001')->assertOk();

    expect($replay->json('data.proof_photos_required'))->toBeTrue()
        ->and(Task::query()->count())->toBe(1);
});

it('counts the post in user_stats.tasks_posted once, not again on a replay', function () {
    $poster = T::poster(1000);
    expect((int) DB::table('user_stats')->where('user_id', $poster->id)->value('tasks_posted'))->toBe(0);

    T::post($poster, T::payload(['deadline_at' => T::deadline(2)]), 'posted-count-0001')->assertCreated();
    expect((int) DB::table('user_stats')->where('user_id', $poster->id)->value('tasks_posted'))->toBe(1);

    T::post($poster, T::payload(['deadline_at' => T::deadline(2)]), 'posted-count-0001')->assertOk();
    expect((int) DB::table('user_stats')->where('user_id', $poster->id)->value('tasks_posted'))->toBe(1);

    T::post($poster, T::payload(['deadline_at' => T::deadline(3)]), 'posted-count-0002')->assertCreated();
    expect((int) DB::table('user_stats')->where('user_id', $poster->id)->value('tasks_posted'))->toBe(2);
});

it('does not count a refused post in tasks_posted, only the next accepted one', function () {
    $poster = T::poster(400);

    assertErrorShape(T::post($poster, T::payload(['points' => 500])), 409, 'INSUFFICIENT_POINTS');
    expect((int) DB::table('user_stats')->where('user_id', $poster->id)->value('tasks_posted'))->toBe(0);

    T::post($poster, T::payload(['points' => 300]))->assertCreated();
    expect((int) DB::table('user_stats')->where('user_id', $poster->id)->value('tasks_posted'))->toBe(1)
        ->and(Task::query()->count())->toBe(1);
});

it('returns the lifecycle keys of a fresh task as null and no worker yet', function () {
    $data = T::post(T::poster(1000), T::payload())->assertCreated()->json('data');

    expect($data['started_at'])->toBeNull()
        ->and($data['proof_submitted_at'])->toBeNull()
        ->and($data['auto_release_at'])->toBeNull()
        ->and($data['completed_at'])->toBeNull()
        ->and($data['completed_by'])->toBeNull();
});
