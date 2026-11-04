<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ApplicationFixtures;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::bootApi('tasks.show'));

function showTask(User $viewer, Task|string $task, array $query = [])
{
    return T::get($viewer, '/api/v1/tasks/'.($task instanceof Task ? $task->ulid : $task), $query);
}

it('shows an open clean task to a stranger without the poster-only keys or the exact pin', function () {
    $task = T::task(T::poster(0), ['title' => 'Hugas ng kotse sa Rizal Boulevard']);

    $response = showTask(T::viewer(), $task)->assertOk();

    expect(array_keys($response->json('data')))->toEqualCanonicalizing(array_values(array_diff(T::TASK_KEYS, T::POSTER_ONLY_KEYS)))
        ->and($response->json('data.ulid'))->toBe($task->ulid)
        ->and($response->json('data.title'))->toBe('Hugas ng kotse sa Rizal Boulevard')
        ->and($response->json('data.my_role'))->not->toBeIn(['poster', 'worker'])
        ->and(array_keys($response->json('data.poster')))->toEqualCanonicalizing(T::POSTER_BLOCK_KEYS)
        ->and($response->json('data.approx_location'))->toHaveKeys(['lat', 'lng', 'radius_m'])
        ->and($response->json('data.approx_location.radius_m'))->toBe(350)
        ->and($response->json('data.distance_km'))->toBeNull();
    T::assertNoExactPin($response);
});

it('shows the poster the full view with role poster and the exact pin', function () {
    $poster = T::poster(0);
    $task = T::task($poster);

    $response = showTask($poster, $task)->assertOk();

    $data = $response->json('data');
    expect(array_keys($data))->toEqualCanonicalizing(T::TASK_KEYS)
        ->and($data['my_role'])->toBe('poster')
        ->and($data['moderation'])->toBe('clean')
        ->and($data['location']['lat'])->toEqualWithDelta(T::PIN_LAT, 0.000001)
        ->and($data['location']['lng'])->toEqualWithDelta(T::PIN_LNG, 0.000001)
        ->and($data['location']['landmark'])->toBe(T::LANDMARK)
        ->and($data['location']['address_text'])->toBe(T::ADDRESS);
});

it('shows the accepted worker the role worker and the exact pin', function () {
    $poster = T::poster(0);
    $worker = T::viewer();
    $task = T::assignedTask($poster, $worker);

    $data = showTask($worker, $task)->assertOk()->json('data');

    expect($data['my_role'])->toBe('worker')
        ->and($data['location']['landmark'])->toBe(T::LANDMARK)
        ->and($data)->not->toHaveKeys(['moderation', 'cancel_reason', 'cancelled_at']);
});

it('measures distance_km to the approximate point, rounded to 0.1 km, only when lat and lng are sent', function () {
    $task = T::taskAt(2.52, 45);
    $viewer = T::viewer();

    $with = showTask($viewer, $task, ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG])->assertOk();
    $without = showTask($viewer, $task)->assertOk();

    expect($with->json('data.distance_km'))->toBe(2.5)
        ->and($without->json('data.distance_km'))->toBeNull();
    T::assertNoExactPin($with);
});

it('returns the same approximate point on every request', function () {
    $task = T::task(T::poster(0));
    $viewer = T::viewer();

    $first = showTask($viewer, $task)->json('data.approx_location');
    $second = showTask($viewer, $task)->json('data.approx_location');

    expect($second)->toBe($first)
        ->and($first['lat'])->toEqualWithDelta($task->approx_location->latitude, 0.00001)
        ->and($first['lng'])->toEqualWithDelta($task->approx_location->longitude, 0.00001);
});

it('lists the task photos by url and sort', function () {
    $task = T::task(T::poster(0));
    TaskPhoto::factory()->create(['task_id' => $task->id, 'path' => "tasks/{$task->ulid}/one.jpg", 'sort' => 0]);
    TaskPhoto::factory()->create(['task_id' => $task->id, 'path' => "tasks/{$task->ulid}/two.jpg", 'sort' => 1]);

    $photos = showTask(T::viewer(), $task)->assertOk()->json('data.photos');

    expect($photos)->toHaveCount(2)
        ->and($photos[0]['url'])->toBe(Storage::disk('public')->url("tasks/{$task->ulid}/one.jpg"))
        ->and($photos[0]['sort'])->toBe(0)
        ->and($photos[1]['sort'])->toBe(1)
        ->and($photos[0])->not->toHaveKeys(['id', 'task_id', 'path']);
});

it('shows the poster moderation and cancel details on their own task', function () {
    $poster = T::poster(0);
    $held = T::task($poster, ['moderation' => TaskModeration::Held]);
    $cancelled = T::task($poster, ['status' => TaskStatus::Cancelled, 'cancel_reason' => 'poster_cancelled', 'cancelled_at' => now()]);

    expect(showTask($poster, $held)->assertOk()->json('data.moderation'))->toBe('held');
    $data = showTask($poster, $cancelled)->assertOk()->json('data');
    expect($data['status'])->toBe('cancelled')
        ->and($data['cancel_reason'])->toBe('poster_cancelled')
        ->and($data['cancelled_at'])->toMatch(AuthFixtures::ISO_Z);
});

it('lets the poster see their held, hidden, cancelled and assigned tasks', function (array $attributes) {
    $poster = T::poster(0);
    $task = T::task($poster, $attributes + ['worker_id' => ($attributes['status'] ?? null) === TaskStatus::Assigned ? T::viewer()->id : null]);

    showTask($poster, $task)->assertOk();
})->with([
    'held' => [['moderation' => TaskModeration::Held]],
    'hidden' => [['moderation' => TaskModeration::Hidden]],
    'cancelled' => [['status' => TaskStatus::Cancelled]],
    'assigned' => [['status' => TaskStatus::Assigned]],
]);

it('answers 404 to a stranger for a task that is not open and clean (:dataset)', function (array $attributes) {
    $task = T::task(T::poster(0), $attributes + ['worker_id' => ($attributes['status'] ?? null) === TaskStatus::Assigned ? T::viewer()->id : null]);

    $response = showTask(T::viewer(), $task);

    assertErrorShape($response, 404, 'NOT_FOUND');
    T::assertNoExactPin($response);
})->with([
    'held' => [['moderation' => TaskModeration::Held]],
    'hidden' => [['moderation' => TaskModeration::Hidden]],
    'cancelled' => [['status' => TaskStatus::Cancelled]],
    'assigned' => [['status' => TaskStatus::Assigned]],
    'in progress' => [['status' => TaskStatus::InProgress]],
    'completed' => [['status' => TaskStatus::Completed]],
]);

it('answers 404 for a soft-deleted task, even to its poster', function () {
    $poster = T::poster(0);
    $task = T::task($poster);
    $task->delete();

    assertErrorShape(showTask(T::viewer(), $task), 404, 'NOT_FOUND');
    assertErrorShape(showTask($poster, $task), 404, 'NOT_FOUND');
});

it('answers 404 for an unknown or malformed ulid', function (string $ulid) {
    showTask(T::viewer(), $ulid)->assertNotFound();
})->with(['unknown' => '01JBF6Q2M8R4T6V8X0Z2B4D6F8', 'malformed' => 'not-a-ulid']);

it('shows a task to a tier 0 user', function () {
    $task = T::task(T::poster(0));

    showTask(T::poster(0, tier: 0), $task)->assertOk();
});

it('requires authentication', function () {
    $task = T::task(T::poster(0));

    $this->getJson("/api/v1/tasks/{$task->ulid}")->assertUnauthorized();
});

it('still lets the accepted worker open a task that was held or hidden', function () {
    $worker = T::viewer();
    $task = T::assignedTask(T::poster(0), $worker);
    $task->forceFill(['moderation' => TaskModeration::Hidden])->save();

    showTask($worker, $task)->assertOk();
});

it('rejects an out-of-range lat or lng with 422', function (string $field, float $value) {
    $task = T::task(T::poster(0));

    AuthFixtures::assertValidationError(showTask(T::viewer(), $task, ['lat' => 9.3, 'lng' => 123.3, $field => $value]), $field);
})->with(['lat' => ['lat', 91.0], 'lng' => ['lng', 181.0]]);

// --- Phase 6: lifecycle keys, work and checkin (plan task 3) ----------------------------

/**
 * An in-progress-and-beyond task with every lifecycle timestamp set, an applicant who was not picked, and a stranger.
 *
 * @return array{poster: User, worker: User, applicant: User, stranger: User, task: Task}
 */
function lifecycleWorld(): array
{
    $poster = T::poster(0);
    $worker = T::viewer();
    $applicant = T::viewer();
    $task = T::assignedTask($poster, $worker, TaskStatus::Completed);
    DB::table('tasks')->where('id', $task->id)->update([
        'started_at' => '2026-11-01 01:00:00', 'proof_submitted_at' => '2026-11-01 03:30:00', 'auto_release_at' => '2026-11-02 03:30:00',
        'completed_at' => '2026-11-02 03:30:00', 'completed_by' => 'auto_release', 'proof_photos_required' => true,
    ]);
    ApplicationFixtures::application($task, $applicant, ['status' => ApplicationStatus::NotSelected]);

    return ['poster' => $poster, 'worker' => $worker, 'applicant' => $applicant, 'stranger' => T::viewer(), 'task' => $task->fresh()];
}

it('shows each role exactly its task keys: checkin for the poster only (:dataset)', function (string $role) {
    $w = lifecycleWorld();

    $data = showTask($w[$role], $w['task'])->assertOk()->json('data');

    $expected = match ($role) {
        'poster' => T::TASK_KEYS,
        'worker' => [...array_diff(T::TASK_KEYS, T::POSTER_ONLY_KEYS), 'location'],
    };
    expect(array_keys($data))->toEqualCanonicalizing(array_values($expected));
})->with(['poster', 'worker']);

it('shows the lifecycle timestamps as ISO 8601 UTC and completed_by', function () {
    $w = lifecycleWorld();

    $data = showTask($w['poster'], $w['task'])->assertOk()->json('data');

    expect($data['proof_photos_required'])->toBeTrue()
        ->and($data['started_at'])->toBe('2026-11-01T01:00:00Z')
        ->and($data['proof_submitted_at'])->toBe('2026-11-01T03:30:00Z')
        ->and($data['auto_release_at'])->toBe('2026-11-02T03:30:00Z')
        ->and($data['completed_at'])->toBe('2026-11-02T03:30:00Z')
        ->and($data['completed_by'])->toBe('auto_release');
});

it('gives an applicant and a stranger of an open task work null, chat_channel null and no checkin', function () {
    $poster = T::poster(0);
    $task = T::task($poster);
    $applicant = T::viewer();
    ApplicationFixtures::application($task, $applicant);

    foreach ([$applicant, T::viewer()] as $viewer) {
        $data = showTask($viewer, $task)->assertOk()->json('data');

        expect(array_keys($data))->toEqualCanonicalizing(array_values(array_diff(T::TASK_KEYS, T::POSTER_ONLY_KEYS)))
            ->and($data['work'])->toBeNull()
            ->and($data['chat_channel'])->toBeNull()
            ->and($data)->not->toHaveKey('checkin');
    }
});
