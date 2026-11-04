<?php

use App\Enums\ApplicationStatus;
use App\Enums\TaskPhotoKind;
use App\Events\ChatMessageSent;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\ImageFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 19: every Phase 6 endpoint, plus the feed, the task detail and the
| two "my" lists, called as the poster, the current worker, a released
| worker, an applicant and a stranger. No response or broadcast holds the
| exact pin (except a task for the poster and the current worker), either
| check-in point, a storage path, a numeric id, flagged or standing_band;
| checkin goes to the poster only, work and the chat to the poster and the
| current worker only.
*/

beforeEach(fn () => W::boot(...W::ROUTES));

/**
 * A task in proof_submitted reached through the real start and proof calls, with photos, a chat and notifications.
 *
 * @return array{poster: User, worker: User, released: User, applicant: User, stranger: User, task: Task, coordinates: list<string>, paths: list<string>}
 */
function workSweepWorld(): array
{
    [$poster, $worker] = W::pair();
    $released = A::worker();
    $applicant = A::worker();
    $task = W::assigned($poster, $worker, ['proof_photos_required' => true]);
    TaskReleasedWorker::factory()->create(['task_id' => $task->id, 'worker_id' => $released->id]);
    A::application($task, $applicant, ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()]);
    A::application($task, $released, ['status' => ApplicationStatus::Released, 'decided_at' => now()]);

    [$startLat, $startLng] = W::nearPin(120, 45);
    [$proofLat, $proofLng] = W::nearPin(80, 200);
    W::start($worker, $task, ['lat' => $startLat, 'lng' => $startLng, 'before_photos' => W::photos(1)])->assertOk();
    W::say($worker, $task, 'Text 0917 000 1234 po')->assertCreated();
    W::send($poster, $task, ['image' => ImageFixtures::fakeJpeg(80, 60), 'body' => 'Ito po ang gate'])->assertCreated();
    W::proof($worker, $task, ['lat' => $proofLat, 'lng' => $proofLng, 'photos' => W::photos(2), 'note' => 'Tapos na po'])->assertOk();

    $paths = [...DB::table('task_photos')->where('task_id', $task->id)->pluck('path')->all(), ...DB::table('chat_messages')->whereNotNull('image_path')->pluck('image_path')->all()];

    return [
        'poster' => $poster, 'worker' => $worker, 'released' => $released, 'applicant' => $applicant, 'stranger' => A::worker(),
        'task' => $task->fresh(),
        'coordinates' => [...W::coordinateStrings($startLat, $startLng), ...W::coordinateStrings($proofLat, $proofLng)],
        'paths' => $paths,
    ];
}

/**
 * @return list<array{0: string, 1: string, 2: string, 3: array<string, mixed>, 4: bool}> name, method, uri, body, returns a task
 */
function workSweepRequests(array $w): array
{
    $ulid = $w['task']->ulid;
    $message = (string) DB::table('chat_messages')->where('task_id', $w['task']->id)->orderByDesc('id')->value('ulid');

    return [
        ['feed', 'GET', '/api/v1/tasks', ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG, 'radius_km' => 10], false],
        ['show task', 'GET', "/api/v1/tasks/{$ulid}", [], true],
        ['my jobs', 'GET', '/api/v1/me/jobs', [], false],
        ['my tasks', 'GET', '/api/v1/me/tasks', [], false],
        ['messages', 'GET', "/api/v1/tasks/{$ulid}/messages", [], false],
        ['notifications', 'GET', '/api/v1/me/notifications', [], false],
        ['work photo unsigned', 'GET', "/api/v1/tasks/{$ulid}/work-photos/before/0", [], false],
        ['chat image unsigned', 'GET', "/api/v1/tasks/{$ulid}/messages/{$message}/image", [], false],
        ['send message', 'POST', "/api/v1/tasks/{$ulid}/messages", ['body' => 'Kumusta po'], false],
        ['read messages', 'POST', "/api/v1/tasks/{$ulid}/messages/read", [], false],
        ['read notifications', 'POST', '/api/v1/me/notifications/read', [], false],
        ['start', 'POST', "/api/v1/tasks/{$ulid}/start", [], true],
        ['proof', 'POST', "/api/v1/tasks/{$ulid}/proof", [], true],
        ['confirm', 'POST', "/api/v1/tasks/{$ulid}/confirm", [], true],
    ];
}

/**
 * The decoded JSON without the poster's checkin block (its flagged key is legal there).
 *
 * @param  array<mixed>  $json
 * @return array<mixed>
 */
function withoutCheckin(array $json): array
{
    unset($json['checkin']);

    foreach ($json as $key => $value) {
        if (is_array($value)) {
            $json[$key] = withoutCheckin($value);
        }
    }

    return $json;
}

/**
 * Every task object in a response: the data itself or each item of a list.
 *
 * @return list<array<string, mixed>>
 */
function taskObjects(TestResponse $response): array
{
    $data = $response->json('data');

    if (! is_array($data)) {
        return [];
    }

    return array_is_list($data) ? array_values(array_filter($data, 'is_array')) : [$data];
}

it('leaks no pin, check-in point, path, numeric id, flag or band to :dataset on any Phase 6 endpoint', function (string $role) {
    $w = workSweepWorld();
    $viewer = $w[$role];
    $isParty = in_array($role, ['poster', 'worker'], true);
    $ids = array_map('strval', [$w['task']->id, ...DB::table('chat_messages')->pluck('id')->all()]);

    foreach (workSweepRequests($w) as [$name, $method, $uri, $body, $returnsTask]) {
        $response = A::call($viewer, $method, $uri, $body);
        $content = (string) $response->getContent();

        expect($response->getStatusCode())->not->toBe(500, "{$name} crashed for {$role}: {$content}");

        if (! ($returnsTask && $isParty && $response->isSuccessful())) {
            foreach (T::SECRET_STRINGS as $secret) {
                expect($content)->not->toContain($secret, "{$name} leaked the exact pin to {$role}");
            }
        }

        foreach ([...$w['coordinates'], ...$w['paths'], 'image_path', 'standing_band', '0917 000 1234', 'proof_location', 'start_location'] as $secret) {
            expect($content)->not->toContain($secret, "{$name} leaked [{$secret}] to {$role}");
        }

        if ($content === '' || ! str_contains((string) $response->headers->get('Content-Type'), 'json')) {
            continue;
        }

        $keys = ['task_id', 'sender_id', 'worker_id', 'image_path', 'path', 'flagged', 'start_location', 'proof_location', 'standing_band', 'version', 'notifiable_id'];
        A::assertNoKeys(withoutCheckin((array) $response->json()), $name === 'notifications' ? $keys : [...$keys, 'id']);

        foreach (taskObjects($response) as $task) {
            if ($role !== 'poster') {
                expect(array_key_exists('checkin', $task))->toBeFalse("{$name} gave checkin to {$role}");
            }

            if (! $isParty && array_key_exists('work', $task)) {
                expect($task['work'])->toBeNull("{$name} gave work to {$role}");
            }

            if (! $isParty && array_key_exists('chat_channel', $task)) {
                expect($task['chat_channel'])->toBeNull("{$name} gave chat_channel to {$role}");
            }
        }
    }

    foreach ($ids as $id) {
        expect(json_encode(W::messages($viewer, $w['task'])->json()))->not->toMatch('/"(task_id|id)":'.$id.'\b/');
    }
})->with(['poster', 'worker', 'released', 'applicant', 'stranger']);

it('keeps the chat to the poster and the current worker', function (string $role, int $status) {
    $w = workSweepWorld();

    W::messages($w[$role], $w['task'])->assertStatus($status);
})->with([
    'poster' => ['poster', 200],
    'worker' => ['worker', 200],
    'released' => ['released', 404],
    'applicant' => ['applicant', 404],
    'stranger' => ['stranger', 404],
]);

it('gives the poster the check-in distances and both parties the work block', function () {
    $w = workSweepWorld();

    $asPoster = W::show($w['poster'], $w['task'])->assertOk()->json('data');
    $asWorker = W::show($w['worker'], $w['task'])->assertOk()->json('data');

    expect(array_keys($asPoster['checkin']))->toEqualCanonicalizing(W::CHECKIN_KEYS)
        ->and($asPoster['checkin']['start_distance_m'])->toEqualWithDelta(120, 1)
        ->and($asPoster['checkin']['proof_distance_m'])->toEqualWithDelta(80, 1)
        ->and(array_keys($asPoster['work']))->toEqualCanonicalizing(W::WORK_KEYS)
        ->and(array_keys($asWorker['work']))->toEqualCanonicalizing(W::WORK_KEYS)
        ->and($asWorker)->not->toHaveKey('checkin')
        ->and($asPoster['photos'])->toBe([])
        ->and(count($asPoster['work']['before_photos']) + count($asPoster['work']['after_photos']))->toBe(3);
});

it('keeps work photos out of the public photos list and the feed card', function () {
    $w = workSweepWorld();
    W::workPhotos($w['task'], TaskPhotoKind::Before, 1);
    DB::table('tasks')->where('id', $w['task']->id)->update(['status' => 'open', 'worker_id' => null]);

    $card = collect(T::get($w['stranger'], '/api/v1/tasks', ['sort' => 'newest'])->assertOk()->json('data'))->firstWhere('ulid', $w['task']->ulid);
    $detail = W::show($w['stranger'], $w['task'])->assertOk()->json('data');

    expect($card['cover_photo_url'] ?? null)->toBeNull()
        ->and($detail['photos'])->toBe([])
        ->and($detail['work'])->toBeNull();
});

it('broadcasts chat payloads without the pin, check-in points, paths, numeric ids or flags', function () {
    Event::fake([ChatMessageSent::class]);
    $w = workSweepWorld();
    W::say($w['worker'], $w['task'], 'Text 0917 000 1234 po')->assertCreated();
    W::send($w['poster'], $w['task'], ['image' => ImageFixtures::fakeJpeg(80, 60)])->assertCreated();

    $events = Event::dispatched(ChatMessageSent::class);
    expect($events)->not->toBeEmpty();

    foreach ($events as [$event]) {
        $payload = $event->broadcastWith();
        $json = (string) json_encode($payload);

        expect(array_keys($payload))->toEqualCanonicalizing(W::CHAT_MESSAGE_KEYS);
        A::assertNoKeys($payload, W::FORBIDDEN_KEYS);

        foreach ([...T::SECRET_STRINGS, ...$w['coordinates'], ...$w['paths'], '0917 000 1234', 'chat/'] as $secret) {
            expect($json)->not->toContain($secret);
        }
    }
});
