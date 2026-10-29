<?php

use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;

/*
| Every Phase 5 endpoint, plus the task feed, task detail and public profile,
| called as each role. The JSON must hold no exact pin (except a TaskResource
| for the poster and the accepted worker), no phone, legal name, birth date,
| coordinates sent at apply time, match_score, numeric id, standing or band.
*/

const SWEEP_LAT = '9.312345';

const SWEEP_LNG = '123.309876';

const SWEEP_LEGAL_NAME = 'Wilfredo Zamora Legalname';

const SWEEP_SECRET_KEYS = ['id', 'task_id', 'worker_id', 'application_id', 'sender_id', 'user_id', 'poster_id', 'match_score', 'phone', 'legal_name', 'birth_date', 'tier', 'standing', 'standing_band', 'path'];

beforeEach(fn () => A::boot());

/**
 * @return array{poster: User, accepted: User, notSelected: User, other: User, stranger: User, released: User, assignedTask: Task, openTask: Task, apps: array<string, Application>}
 */
function privacyWorld(): array
{
    $poster = T::poster(2000);
    A::setStanding($poster, 70);
    $accepted = A::worker(2);
    $accepted->forceFill(['legal_name' => SWEEP_LEGAL_NAME, 'birth_date' => '1990-04-12'])->save();
    $notSelected = A::worker(standing: 40);
    $other = A::worker();
    $stranger = A::worker();
    $released = A::worker();

    [$assigned, $acceptedApplication] = A::assigned($poster, $accepted);
    $notSelectedApplication = A::application($assigned, $notSelected, ['status' => ApplicationStatus::NotSelected, 'decided_at' => now(), 'match_score' => 61, 'distance_m' => 800]);

    $open = A::lockedTask($poster);
    $otherApplication = A::application($open, $other, ['note' => 'Tawag [number hidden] po', 'match_score' => 77, 'distance_m' => 600, 'shortlisted' => true, 'worker_questions' => 1]);
    $releasedApplication = A::application($open, $released, ['status' => ApplicationStatus::Released, 'decided_at' => now(), 'match_score' => 33]);
    TaskReleasedWorker::factory()->create(['task_id' => $open->id, 'worker_id' => $released->id, 'reason' => 'Nagkasakit po ako, sikreto.']);
    DB::table('application_messages')->insert(['application_id' => $otherApplication->id, 'sender_id' => $other->id, 'body' => 'Tanong po', 'created_at' => now()]);

    return [
        'poster' => $poster, 'accepted' => $accepted, 'notSelected' => $notSelected, 'other' => $other, 'stranger' => $stranger, 'released' => $released,
        'assignedTask' => $assigned, 'openTask' => $open,
        'apps' => ['accepted' => $acceptedApplication, 'notSelected' => $notSelectedApplication, 'other' => $otherApplication, 'released' => $releasedApplication],
    ];
}

/**
 * Reads first, then writes, with the ones that change the world last.
 *
 * @return list<array{0: string, 1: string, 2: string, 3: array<string, mixed>, 4: bool}> name, method, uri, body, returns a task
 */
function privacyRequests(array $w): array
{
    $assigned = $w['assignedTask']->ulid;
    $open = $w['openTask']->ulid;
    $apps = $w['apps'];

    return [
        ['feed nearest', 'GET', '/api/v1/tasks', ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG, 'radius_km' => 10], false],
        ['feed newest', 'GET', '/api/v1/tasks', ['sort' => 'newest'], false],
        ['show assigned task', 'GET', "/api/v1/tasks/{$assigned}", [], true],
        ['show open task', 'GET', "/api/v1/tasks/{$open}", [], true],
        ['user poster', 'GET', "/api/v1/users/{$w['poster']->ulid}", [], false],
        ['user accepted', 'GET', "/api/v1/users/{$w['accepted']->ulid}", [], false],
        ['user other', 'GET', "/api/v1/users/{$w['other']->ulid}", [], false],
        ['applicants assigned', 'GET', "/api/v1/tasks/{$assigned}/applications", ['status' => 'all'], false],
        ['applicants open', 'GET', "/api/v1/tasks/{$open}/applications", ['status' => 'all'], false],
        ['show application accepted', 'GET', "/api/v1/applications/{$apps['accepted']->ulid}", [], false],
        ['show application not selected', 'GET', "/api/v1/applications/{$apps['notSelected']->ulid}", [], false],
        ['show application other', 'GET', "/api/v1/applications/{$apps['other']->ulid}", [], false],
        ['show application released', 'GET', "/api/v1/applications/{$apps['released']->ulid}", [], false],
        ['messages other', 'GET', "/api/v1/applications/{$apps['other']->ulid}/messages", [], false],
        ['my applications', 'GET', '/api/v1/me/applications', [], false],
        ['photo unsigned', 'GET', "/api/v1/applications/{$apps['other']->ulid}/photos/0", [], false],
        ['apply open', 'POST', "/api/v1/tasks/{$open}/applications", ['earliest_start_at' => now()->addHours(2)->utc()->toIso8601ZuluString(), 'note' => 'Tawag 0917 000 1234', 'lat' => SWEEP_LAT, 'lng' => SWEEP_LNG], false],
        ['apply assigned', 'POST', "/api/v1/tasks/{$assigned}/applications", ['earliest_start_at' => now()->addHours(2)->utc()->toIso8601ZuluString(), 'lat' => SWEEP_LAT, 'lng' => SWEEP_LNG], false],
        ['message other', 'POST', "/api/v1/applications/{$apps['other']->ulid}/messages", ['body' => 'Sagot po'], false],
        ['shortlist other', 'POST', "/api/v1/applications/{$apps['other']->ulid}/shortlist", ['shortlisted' => true], false],
        ['close open', 'POST', "/api/v1/tasks/{$open}/applications/close", [], true],
        ['withdraw assigned', 'POST', "/api/v1/tasks/{$assigned}/withdraw", ['reason' => 'sikreto'], false],
        ['withdraw open', 'POST', "/api/v1/tasks/{$open}/withdraw", [], false],
        ['delete application other', 'DELETE', "/api/v1/applications/{$apps['other']->ulid}", [], false],
        ['accept other', 'POST', "/api/v1/applications/{$apps['other']->ulid}/accept", [], true],
    ];
}

it('leaks no pin, phone, legal name, coordinates, score, id, standing or band to :dataset on any endpoint', function (string $role) {
    $w = privacyWorld();
    $viewer = $w[$role];
    $phones = User::query()->pluck('phone')->all();

    foreach (privacyRequests($w) as [$name, $method, $uri, $body, $returnsTask]) {
        $response = $name === 'apply open' || $name === 'apply assigned'
            ? A::apply($viewer, substr($uri, strlen('/api/v1/tasks/'), 26), $body, defaults: false)
            : A::call($viewer, $method, $uri, $body);
        $content = (string) $response->getContent();

        expect($response->getStatusCode())->not->toBe(500, "{$name} crashed: {$content}");

        $pinAllowed = $returnsTask && ($role === 'poster' || ($role === 'accepted' && $name === 'show assigned task'));

        if (! $pinAllowed) {
            foreach (T::SECRET_STRINGS as $secret) {
                expect($content)->not->toContain($secret, "{$name} leaked the exact pin to {$role}");
            }
        }

        foreach ([...$phones, SWEEP_LAT, SWEEP_LNG, SWEEP_LEGAL_NAME, '1990-04-12', 'sikreto', 'standing', 'match_score', 'create_key'] as $secret) {
            expect($content)->not->toContain($secret, "{$name} leaked [{$secret}] to {$role}");
        }

        if ($content === '') {
            expect($response->getStatusCode())->toBe(204, "{$name} returned an empty body to {$role}");
        } else {
            A::assertNoKeys((array) $response->json(), SWEEP_SECRET_KEYS);
        }
    }
})->with(['poster', 'accepted', 'notSelected', 'other', 'stranger', 'released']);

it('puts standing in GET /me of the user themselves and nowhere else', function () {
    $w = privacyWorld();

    $own = T::get($w['poster'], '/api/v1/me')->assertOk();
    $theirs = T::get($w['other'], '/api/v1/me')->assertOk();

    expect($own->json('data.stats.standing'))->toBe(70)
        ->and($theirs->json('data.stats.standing'))->toBe(100)
        ->and((string) T::get($w['stranger'], "/api/v1/users/{$w['poster']->ulid}")->getContent())->not->toContain('standing');
});
