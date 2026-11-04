<?php

use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\ImageFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 9: POST /tasks/{ulid}/start, assigned -> in_progress, with an
| optional check-in (distance to the exact pin, flagged over
| location.checkin_flag_m or when no location is sent) and 0-4 "before"
| photos on the private proofs disk.
*/

beforeEach(fn () => W::boot('tasks.start', 'tasks.work-photos.show'));

/**
 * @return array{poster: User, worker: User, task: Task}
 */
function startWorld(array $attributes = []): array
{
    [$poster, $worker] = W::pair();
    $worker->forceFill(['display_name' => 'Ben'])->save();

    return ['poster' => $poster, 'worker' => $worker->fresh(), 'task' => W::assigned($poster, $worker, $attributes)];
}

it('starts the task: 200 Task with status in_progress, started_at now and version + 1', function () {
    $w = startWorld();
    $this->freezeSecond();

    $response = W::startNear($w['worker'], $w['task'])->assertOk();

    $fresh = $w['task']->fresh();
    expect($response->json('data.ulid'))->toBe($w['task']->ulid)
        ->and($response->json('data.status'))->toBe('in_progress')
        ->and($response->json('data.started_at'))->toBe(now()->utc()->toIso8601ZuluString())
        ->and(array_keys($response->json('data')))->toEqualCanonicalizing([...array_diff(T::TASK_KEYS, T::POSTER_ONLY_KEYS), 'location'])
        ->and($fresh->status)->toBe(TaskStatus::InProgress)
        ->and($fresh->started_at->toIso8601ZuluString())->toBe(now()->utc()->toIso8601ZuluString())
        ->and($fresh->version)->toBe($w['task']->version + 1);
});

it('tells the poster with task_started, as a row and a push, and writes a system message', function () {
    $w = startWorld();
    W::devices($w['poster'], 2);

    W::startNear($w['worker'], $w['task'], 137)->assertOk();

    $notices = A::notices($w['poster'], 'task_started');
    expect($notices)->toHaveCount(1)
        ->and($notices[0]['data']['task_ulid'])->toBe($w['task']->ulid)
        ->and(W::pushKinds($w['poster']))->toBe(['task_started', 'task_started'])
        ->and(A::noticeCount($w['worker']))->toBe(0)
        ->and(json_encode($notices[0]['data']))->not->toContain('137');
    $system = DB::table('chat_messages')->where('task_id', $w['task']->id)->sole();
    expect($system->type)->toBe('system')
        ->and($system->sender_id)->toBeNull()
        ->and((int) $system->worker_id)->toBe($w['worker']->id)
        ->and($system->body)->toBe('Ben started the task.');
});

it('stores the check-in distance to the exact pin, rounded to the metre, and no flag under 500 m', function () {
    $w = startWorld();
    [$lat, $lng] = W::nearPin(120);

    W::start($w['worker'], $w['task'], ['lat' => $lat, 'lng' => $lng])->assertOk();

    $location = DB::table('task_locations')->where('task_id', $w['task']->id)->selectRaw('start_distance_m, ST_Latitude(start_location) AS lat, ST_Longitude(start_location) AS lng')->first();
    expect((int) $location->start_distance_m)->toEqualWithDelta(W::expectedDistance($lat, $lng), 1)
        ->and((int) $location->start_distance_m)->toEqualWithDelta(120, 1)
        ->and((float) $location->lat)->toEqualWithDelta($lat, 0.000001)
        ->and((float) $location->lng)->toEqualWithDelta($lng, 0.000001)
        ->and($w['task']->fresh()->checkin_flag)->toBeFalse();
});

it('flags a check-in 650 m from the pin', function () {
    $w = startWorld();

    W::startNear($w['worker'], $w['task'], 650)->assertOk();

    expect($w['task']->fresh()->checkin_flag)->toBeTrue()
        ->and((int) DB::table('task_locations')->where('task_id', $w['task']->id)->value('start_distance_m'))->toEqualWithDelta(650, 1);
});

it('follows location.checkin_flag_m', function () {
    W::setSetting('location', 'checkin_flag_m', 100);
    $w = startWorld();

    W::startNear($w['worker'], $w['task'], 120)->assertOk();

    expect($w['task']->fresh()->checkin_flag)->toBeTrue();
});

it('starts without a location: no distance, no point, and the check-in is flagged', function () {
    $w = startWorld();

    W::start($w['worker'], $w['task'])->assertOk();

    $location = DB::table('task_locations')->where('task_id', $w['task']->id)->first(['start_distance_m', 'start_location']);
    expect($location->start_distance_m)->toBeNull()
        ->and($location->start_location)->toBeNull()
        ->and($w['task']->fresh()->checkin_flag)->toBeTrue();
});

it('shows the check-in distances to the poster only, never coordinates', function () {
    $w = startWorld();
    [$lat, $lng] = W::nearPin(120, 45);
    $started = W::start($w['worker'], $w['task'], ['lat' => $lat, 'lng' => $lng])->assertOk();

    $asPoster = W::show($w['poster'], $w['task'])->assertOk();
    $asWorker = W::show($w['worker'], $w['task'])->assertOk();

    expect(array_keys($asPoster->json('data.checkin')))->toEqualCanonicalizing(W::CHECKIN_KEYS)
        ->and($asPoster->json('data.checkin.start_distance_m'))->toEqualWithDelta(120, 1)
        ->and($asPoster->json('data.checkin.proof_distance_m'))->toBeNull()
        ->and($asPoster->json('data.checkin.flagged'))->toBeFalse()
        ->and($asWorker->json('data'))->not->toHaveKey('checkin')
        ->and($started->json('data'))->not->toHaveKey('checkin');

    foreach ([$started, $asPoster, $asWorker] as $response) {
        W::assertPrivate($response, W::coordinateStrings($lat, $lng), pinAllowed: true, keys: W::TASK_FORBIDDEN_KEYS);
    }
});

it('stores 0 to 4 before photos as kind before on the proofs disk (:dataset)', function (int $count) {
    $w = startWorld();

    $response = W::startNear($w['worker'], $w['task'], 40, ['before_photos' => W::photos($count)])->assertOk();

    $rows = TaskPhoto::query()->where('task_id', $w['task']->id)->where('kind', TaskPhotoKind::Before)->orderBy('sort')->get();
    expect($rows)->toHaveCount($count)
        ->and($rows->pluck('sort')->all())->toBe($count === 0 ? [] : range(0, $count - 1))
        ->and($response->json('data.work.before_photos'))->toHaveCount($count)
        ->and($response->json('data.photos'))->toBe([]);

    foreach ($rows as $row) {
        expect($row->path)->toStartWith("proofs/{$w['task']->ulid}/before/")
            ->and($row->path)->toEndWith('.jpg')
            ->and(strlen(pathinfo($row->path, PATHINFO_FILENAME)))->toBe(40);
        Storage::disk('proofs')->assertExists($row->path);
    }

    expect(Storage::disk('public')->allFiles())->toBe([]);
})->with([0, 1, 4]);

it('refuses a fifth before photo with 422 and leaves no file or row', function () {
    $w = startWorld();

    AuthFixtures::assertValidationError(W::startNear($w['worker'], $w['task'], 40, ['before_photos' => W::photos(5)]), 'before_photos');

    expect(Storage::disk('proofs')->allFiles())->toBe([])
        ->and(TaskPhoto::query()->count())->toBe(0)
        ->and($w['task']->fresh()->status)->toBe(TaskStatus::Assigned);
});

it('follows limits.max_proof_photos for before photos', function () {
    W::setSetting('limits', 'max_proof_photos', 2);
    $w = startWorld();

    AuthFixtures::assertValidationError(W::startNear($w['worker'], $w['task'], 40, ['before_photos' => W::photos(3)]), 'before_photos');
});

it('refuses a before photo that is not an image with 422 on the item', function () {
    $w = startWorld();

    AuthFixtures::assertValidationError(W::startNear($w['worker'], $w['task'], 40, ['before_photos' => [UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf')]]), 'before_photos.0');
    expect(Storage::disk('proofs')->allFiles())->toBe([]);
});

it('shows the before photos as signed urls in work to the poster and the worker', function () {
    $w = startWorld();
    W::startNear($w['worker'], $w['task'], 40, ['before_photos' => W::photos(2)])->assertOk();

    foreach ([$w['poster'], $w['worker']] as $viewer) {
        $work = W::show($viewer, $w['task'])->assertOk()->json('data.work');

        expect(array_keys($work))->toEqualCanonicalizing(W::WORK_KEYS)
            ->and($work['note'])->toBeNull()
            ->and($work['after_photos'])->toBe([])
            ->and($work['before_photos'])->toHaveCount(2)
            ->and(array_keys($work['before_photos'][0]))->toEqualCanonicalizing(W::WORK_PHOTO_KEYS)
            ->and(array_column($work['before_photos'], 'sort'))->toBe([0, 1]);

        $url = $work['before_photos'][0]['url'];
        expect($url)->toContain('/work-photos/before/0')->toContain('signature=');
        $photo = A::guest()->get($url);
        $photo->assertOk();
        expect($photo->headers->get('Content-Type'))->toBe('image/jpeg');
    }
});

it('stores before photos without EXIF GPS', function () {
    $w = startWorld();

    W::startNear($w['worker'], $w['task'], 40, ['before_photos' => [ImageFixtures::jpegWithGps()]])->assertOk();

    $stored = Storage::disk('proofs')->path((string) TaskPhoto::query()->value('path'));
    $exif = @exif_read_data($stored);
    expect(is_array($exif) ? $exif : [])->not->toHaveKey('GPSLatitude');
});

it('answers a replay by the same worker with 200, no second bump, notice or system message, and deletes the replay files', function () {
    $w = startWorld();
    W::startNear($w['worker'], $w['task'], 40, ['before_photos' => W::photos(1)])->assertOk();
    $version = $w['task']->fresh()->version;
    $files = Storage::disk('proofs')->allFiles();

    $replay = W::startNear($w['worker'], $w['task'], 900, ['before_photos' => W::photos(2)])->assertOk();

    expect($replay->json('data.status'))->toBe('in_progress')
        ->and($w['task']->fresh()->version)->toBe($version)
        ->and($w['task']->fresh()->checkin_flag)->toBeFalse()
        ->and(A::noticeCount($w['poster'], 'task_started'))->toBe(1)
        ->and(DB::table('chat_messages')->where('task_id', $w['task']->id)->count())->toBe(1)
        ->and(TaskPhoto::query()->where('task_id', $w['task']->id)->count())->toBe(1)
        ->and(Storage::disk('proofs')->allFiles())->toBe($files);
});

it('refuses the poster with 403', function () {
    $w = startWorld();

    assertErrorShape(W::startNear($w['poster'], $w['task']), 403, 'FORBIDDEN');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Assigned);
});

it('answers 404 to a stranger and to a released worker', function () {
    $w = startWorld();
    $released = A::worker();
    TaskReleasedWorker::factory()->create(['task_id' => $w['task']->id, 'worker_id' => $released->id]);

    assertErrorShape(W::startNear(A::worker(), $w['task']), 404, 'NOT_FOUND');
    assertErrorShape(W::startNear($released, $w['task']), 404, 'NOT_FOUND');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Assigned);
});

it('answers an applicant of an open task with 403 and changes nothing', function () {
    $task = A::lockedTask(T::poster(1000));
    $applicant = A::worker();
    A::application($task, $applicant);

    assertErrorShape(W::startNear($applicant, $task), 403, 'FORBIDDEN');
    expect($task->fresh()->status)->toBe(TaskStatus::Open);
});

it('refuses to start a task that is :dataset with 409 INVALID_TRANSITION and deletes the uploaded files', function (TaskStatus $status) {
    $w = startWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['status' => $status->value]);

    $response = W::startNear($w['worker'], $w['task'], 40, ['before_photos' => W::photos(1)]);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($response->json('errors'))->toBe(['status' => $status->value])
        ->and(Storage::disk('proofs')->allFiles())->toBe([])
        ->and(TaskPhoto::query()->count())->toBe(0)
        ->and(A::noticeCount($w['poster'], 'task_started'))->toBe(0);
})->with([TaskStatus::ProofSubmitted, TaskStatus::Completed, TaskStatus::Cancelled, TaskStatus::Disputed]);

it('refuses a suspended worker with 403 ACCOUNT_SUSPENDED', function () {
    $w = startWorld();
    $w['worker']->forceFill(['status' => UserStatus::Suspended])->save();

    assertErrorShape(W::startNear($w['worker'], $w['task']), 403, 'ACCOUNT_SUSPENDED');
});

it('refuses lat without lng, a non-numeric point and a point outside the service area with 422 (:dataset)', function (array $body, string $field) {
    $w = startWorld();

    AuthFixtures::assertValidationError(W::start($w['worker'], $w['task'], $body), $field);
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Assigned);
})->with([
    'lat only' => [['lat' => T::PIN_LAT], 'lng'],
    'lng only' => [['lng' => T::PIN_LNG], 'lat'],
    'not numeric' => [['lat' => 'north', 'lng' => T::PIN_LNG], 'lat'],
    'outside the area' => [['lat' => 14.5995, 'lng' => 120.9842], 'lat'],
]);

it('allows a start after the deadline (Q10)', function () {
    $w = startWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['deadline_at' => now()->subHour()]);

    W::startNear($w['worker'], $w['task'])->assertOk();

    expect($w['task']->fresh()->status)->toBe(TaskStatus::InProgress);
});

it('moves no points and changes no standing', function () {
    $w = startWorld();
    $before = WF::state();

    W::startNear($w['worker'], $w['task'])->assertOk();

    expect(WF::state())->toBe($before)
        ->and(A::standing($w['worker']))->toBe(100)
        ->and(A::standing($w['poster']))->toBe(100);
});

it('ignores a client-sent status, started_at, distance or flag', function () {
    $w = startWorld();

    W::startNear($w['worker'], $w['task'], 40, ['status' => 'completed', 'started_at' => '2020-01-01T00:00:00Z', 'start_distance_m' => 0, 'checkin_flag' => true, 'worker_id' => A::worker()->id])->assertOk();

    $fresh = $w['task']->fresh();
    expect($fresh->status)->toBe(TaskStatus::InProgress)
        ->and($fresh->started_at->year)->toBe((int) now()->year)
        ->and($fresh->checkin_flag)->toBeFalse()
        ->and($fresh->worker_id)->toBe($w['worker']->id);
});
