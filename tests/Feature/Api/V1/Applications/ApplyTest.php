<?php

use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\Category;
use App\Models\ModerationWord;
use App\Models\Task;
use App\Models\User;
use App\Models\UserCategoryStat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as W;

beforeEach(fn () => A::boot());

/**
 * An open task whose deadline is exactly three days away, as in the worked match score example.
 */
function applyTask(array $attributes = []): Task
{
    return A::task(T::poster(0), $attributes + ['deadline_at' => now()->addDays(3)]);
}

/**
 * Every table's rows as one JSON string, binary columns substituted.
 */
function everythingStored(): string
{
    $dump = '';

    foreach (DB::select('SHOW TABLES') as $row) {
        $table = array_values((array) $row)[0];
        $dump .= json_encode(DB::table($table)->get(), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    return $dump;
}

it('creates a pending application and returns exactly the MyApplication keys', function () {
    $task = applyTask();
    $worker = A::worker();

    $response = A::apply($worker, $task, ['note' => 'Kaya ko po ito bukas ng umaga.'])->assertCreated();

    $data = $response->json('data');
    expect(array_keys($data))->toEqualCanonicalizing(A::MY_APPLICATION_KEYS)
        ->and(array_keys($data['task']))->toEqualCanonicalizing(A::MY_APPLICATION_TASK_KEYS)
        ->and($data['status'])->toBe('pending')
        ->and($data['note'])->toBe('Kaya ko po ito bukas ng umaga.')
        ->and($data['photos'])->toBe([])
        ->and($data['poster_questions'])->toBe(0)
        ->and($data['worker_questions'])->toBe(0)
        ->and($data['max_questions'])->toBe(3)
        ->and($data['task'])->toEqual(['ulid' => $task->ulid, 'title' => $task->title, 'points' => $task->points, 'deadline_at' => $task->deadline_at->toIso8601ZuluString()])
        ->and($data['created_at'])->toMatch(AuthFixtures::ISO_Z)
        ->and($data['earliest_start_at'])->toMatch(AuthFixtures::ISO_Z)
        ->and($data['decided_at'])->toBeNull();
    A::assertNoKeys($response->json(), A::FORBIDDEN_KEYS);
});

it('stores the application against the task and worker and counts it on the task', function () {
    $task = applyTask();
    $worker = A::worker();

    $ulid = A::apply($worker, $task)->assertCreated()->json('data.ulid');

    $application = Application::query()->where('ulid', $ulid)->sole();
    $fresh = $task->fresh();
    expect($application->task_id)->toBe($task->id)
        ->and($application->worker_id)->toBe($worker->id)
        ->and($application->status)->toBe(ApplicationStatus::Pending)
        ->and($application->shortlisted)->toBeFalse()
        ->and($application->decided_at)->toBeNull()
        ->and($fresh->applicant_count)->toBe(1)
        ->and($fresh->shortlist_count)->toBe(0)
        ->and($fresh->version)->toBe($task->version)
        ->and($fresh->applications_open)->toBeTrue();
    A::assertInvariants($task);
});

it('sets first_applicant_at once, on the first application', function () {
    $task = applyTask();
    A::apply(A::worker(), $task)->assertCreated();
    $first = $task->fresh()->first_applicant_at;
    expect($first)->not->toBeNull();

    $this->travel(5)->minutes();
    A::apply(A::worker(), $task)->assertCreated();

    expect($task->fresh()->first_applicant_at->equalTo($first))->toBeTrue()
        ->and($task->fresh()->applicant_count)->toBe(2);
});

it('computes distance_m on the server to the approximate point, never to the exact pin', function () {
    $task = applyTask();
    $approx = $task->approx_location;
    [$lat, $lng] = T::destination($approx->latitude, $approx->longitude, 700, 135);
    $worker = A::worker();

    A::apply($worker, $task, ['lat' => $lat, 'lng' => $lng])->assertCreated();

    $stored = (int) Application::query()->where('worker_id', $worker->id)->value('distance_m');
    $toApprox = T::haversine($lat, $lng, $approx->latitude, $approx->longitude);
    $toPin = T::haversine($lat, $lng, T::PIN_LAT, T::PIN_LNG);
    expect(abs($stored - $toApprox))->toBeLessThanOrEqual(1.5)
        ->and(abs($stored - $toPin))->toBeGreaterThan(100);
});

it('stores a null distance when no location is sent', function () {
    $task = applyTask();
    $worker = A::worker();

    A::apply($worker, $task)->assertCreated();

    expect(Application::query()->where('worker_id', $worker->id)->value('distance_m'))->toBeNull();
});

it('stores the coordinates the worker sent nowhere', function () {
    $task = applyTask();

    A::apply(A::worker(), $task, ['lat' => 9.310237, 'lng' => 123.302151])->assertCreated();

    expect(everythingStored())->not->toContain('9.310237')->not->toContain('123.302151');
});

it('reads category_done from the worker history in the task category, 0 without a row', function () {
    $task = applyTask();
    $withHistory = A::worker();
    $other = Category::factory()->create(['key' => 'gardening']);
    UserCategoryStat::factory()->create(['user_id' => $withHistory->id, 'category_id' => $task->category_id, 'completed_count' => 3]);
    UserCategoryStat::factory()->create(['user_id' => $withHistory->id, 'category_id' => $other->id, 'completed_count' => 9]);
    $fresh = A::worker();

    A::apply($withHistory, $task)->assertCreated();
    A::apply($fresh, $task)->assertCreated();

    expect((int) Application::query()->where('worker_id', $withHistory->id)->value('category_done'))->toBe(3)
        ->and((int) Application::query()->where('worker_id', $fresh->id)->value('category_done'))->toBe(0);
});

it('scores the worked examples on the server, with distance no longer part of the score (owner, 2026-10-29) (:dataset)', function (array $stats, int $done, int $meters, ?int $startInHours, int $score) {
    $task = applyTask();
    $approx = $task->approx_location;
    $worker = A::worker(stats: $stats);
    UserCategoryStat::factory()->create(['user_id' => $worker->id, 'category_id' => $task->category_id, 'completed_count' => $done]);
    $body = ['earliest_start_at' => ($startInHours === null ? now() : now()->addHours($startInHours))->utc()->toIso8601ZuluString()];

    if ($meters > 0) {
        [$lat, $lng] = T::destination($approx->latitude, $approx->longitude, $meters, 90);
        $body += ['lat' => $lat, 'lng' => $lng];
    }

    A::apply($worker, $task, $body)->assertCreated();

    expect((int) Application::query()->where('worker_id', $worker->id)->value('match_score'))->toBe($score);
})->with([
    'Ben 86' => [['rating_avg' => 4.8, 'rating_count' => 12, 'rating_sum' => 58, 'tasks_done' => 21], 3, 600, null, 86],
    'Dodong 55' => [['rating_avg' => 4.2, 'rating_count' => 5, 'rating_sum' => 21, 'tasks_done' => 9], 0, 4200, 24, 55],
    'Carla 50' => [[], 0, 300, 5, 50],
    'Ella 52' => [['rating_avg' => 3.9, 'rating_count' => 8, 'rating_sum' => 31, 'tasks_done' => 10], 1, 0, 48, 52],
]);

it('ignores client fields for match_score, distance_m, category_done, status, shortlisted and standing', function () {
    $task = applyTask();
    $worker = A::worker();

    A::apply($worker, $task, [
        'match_score' => 100, 'distance_m' => 5, 'category_done' => 9, 'status' => 'accepted',
        'shortlisted' => true, 'standing' => 0, 'decided_at' => now()->toIso8601ZuluString(), 'worker_id' => 999999,
        'poster_questions' => 3, 'worker_questions' => 3,
    ])->assertCreated();

    $row = Application::query()->where('task_id', $task->id)->sole();
    expect($row->worker_id)->toBe($worker->id)
        ->and($row->status)->toBe(ApplicationStatus::Pending)
        ->and($row->shortlisted)->toBeFalse()
        ->and($row->match_score)->toBe(50)
        ->and($row->distance_m)->toBeNull()
        ->and($row->category_done)->toBe(0)
        ->and($row->decided_at)->toBeNull()
        ->and($row->poster_questions)->toBe(0)
        ->and($row->worker_questions)->toBe(0)
        ->and(A::standing($worker))->toBe(100);
});

it('masks phones, links and emails in the note and stores only the masked text', function () {
    $task = applyTask();
    $worker = A::worker();
    $note = 'Tawag 0917 000 1234, fb.com/ben.s.dgte o ben.s@gmail.com po.';

    $response = A::apply($worker, $task, ['note' => $note])->assertCreated();

    $masked = 'Tawag [number hidden], [link hidden] o [email hidden] po.';
    expect($response->json('data.note'))->toBe($masked)
        ->and(Application::query()->where('worker_id', $worker->id)->value('note'))->toBe($masked)
        ->and(everythingStored())->not->toContain('0917 000 1234')->not->toContain('ben.s.dgte')->not->toContain('ben.s@gmail.com');
});

it('accepts an application without a note', function () {
    $worker = A::worker();

    $response = A::apply($worker, applyTask())->assertCreated();

    expect($response->json('data.note'))->toBeNull();
});

it('lets a worker with a standing of 30 apply, since low standing blocks nothing', function () {
    $worker = A::worker(standing: 30);

    A::apply($worker, applyTask())->assertCreated();

    expect(A::standing($worker))->toBe(30);
});

it('lets a tier 2 worker apply as well as a tier 1 worker (:dataset)', function (int $tier) {
    A::apply(A::worker($tier), applyTask())->assertCreated();
})->with([1, 2]);

it('tells the poster of a new applicant after commit, without the note, a phone or the pin', function () {
    $task = applyTask();
    $worker = A::worker();

    A::apply($worker, $task, ['note' => 'Tawag 0917 000 1234 po, kaya ko ito.'])->assertCreated();

    $notice = A::notices($task->poster_id, 'new_applicant')->sole();
    expect(array_keys($notice['data']))->toEqualCanonicalizing(A::TASK_NOTICE_KEYS)
        ->and($notice['data']['task_ulid'])->toBe($task->ulid)
        ->and($notice['data']['body'])->not->toContain('0917')->not->toContain('kaya ko ito')->not->toContain('number hidden')
        ->and(json_encode($notice))->not->toContain(T::LANDMARK)
        ->and(A::noticeCount($worker))->toBe(0);
});

it('moves no points: the ledger rows and every wallet stay as they were', function () {
    $task = A::lockedTask();
    $worker = A::worker();
    $before = W::state();

    A::apply($worker, $task)->assertCreated();

    expect(W::state())->toBe($before);
    $this->artisan('ledger:check')->assertExitCode(0);
});

it('requires authentication', function () {
    $task = applyTask();

    A::guest()->postJson("/api/v1/tasks/{$task->ulid}/applications", A::applyBody())->assertUnauthorized();
    expect(Application::query()->count())->toBe(0);
});

it('does not write the applicant list photos or any file when no photo is sent', function () {
    A::apply(A::worker(), applyTask())->assertCreated();

    expect(Storage::disk('applications')->allFiles())->toBe([]);
});

it('leaves other tasks and users untouched', function () {
    $task = applyTask();
    $other = applyTask();
    $bystander = A::worker();

    A::apply(A::worker(), $task)->assertCreated();

    expect($other->fresh()->applicant_count)->toBe(0)
        ->and(A::noticeCount($bystander))->toBe(0)
        ->and(User::query()->count())->toBeGreaterThan(2);
});

it('never lists the review word as a block: a review word is let through', function () {
    ModerationWord::factory()->create(['word' => 'maybeword', 'action' => 'review']);
    $worker = A::worker();

    A::apply($worker, applyTask(), ['note' => 'I have a maybeword here'])->assertCreated();

    expect(Application::query()->where('worker_id', $worker->id)->value('note'))->toBe('I have a maybeword here');
});

it('masks a disguised contact in the apply note (:dataset)', function (string $note, string $placeholder) {
    $worker = A::worker();

    $response = A::apply($worker, applyTask(), ['note' => $note])->assertCreated();

    expect($response->json('data.note'))->toContain($placeholder)
        ->and(Application::query()->where('worker_id', $worker->id)->value('note'))->not->toMatch('/\p{Nd}{3}/u');
})->with([
    'semicolons' => ['Tawag 0917;123;4567 po', '[number hidden]'],
    'peso sign before a mobile' => ['₱0917.123.4567', '[number hidden]'],
    'Spanish words' => ['cero nuebe uno siete uno dos tres cuatro cinco seis siete', '[number hidden]'],
    'bare handle' => ['add me @juandc88', '[contact hidden]'],
    'fullwidth link' => ['ｆａｃｅｂｏｏｋ．ｃｏｍ/x', '[link hidden]'],
]);
