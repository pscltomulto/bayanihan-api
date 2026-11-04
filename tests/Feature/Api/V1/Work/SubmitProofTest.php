<?php

use App\Enums\ApplicationStatus;
use App\Enums\ModerationAction;
use App\Enums\TaskPhotoKind;
use App\Enums\TaskStatus;
use App\Models\ModerationWord;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Models\User;
use App\Services\ContactMasker;
use App\Services\TaskService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 10: POST /tasks/{ulid}/proof (the worker's "Report"),
| in_progress -> proof_submitted, with 1-4 after photos when the poster asked
| for photos and 0-4 otherwise, a masked note, a second check-in, and
| auto_release_at = proof time + timers.auto_release_hours.
*/

beforeEach(fn () => W::boot('tasks.proof', 'tasks.work-photos.show'));

/**
 * @return array{poster: User, worker: User, task: Task}
 */
function proofWorld(bool $photosRequired = false): array
{
    [$poster, $worker] = W::pair();
    $worker->forceFill(['display_name' => 'Ben'])->save();
    $task = W::started($poster, $worker, ['proof_photos_required' => $photosRequired, 'title' => 'Car wash sa Piapi']);

    return ['poster' => $poster, 'worker' => $worker->fresh(), 'task' => $task];
}

function proofNear(User $worker, Task $task, array $body = [], float $meters = 30)
{
    [$lat, $lng] = W::nearPin($meters, 180);

    return W::proof($worker, $task, $body + ['lat' => $lat, 'lng' => $lng]);
}

it('submits the proof: 200 Task proof_submitted, proof_submitted_at now, auto_release_at 24 hours later, version + 1', function () {
    Carbon::setTestNow('2026-11-04 07:00:00');
    $w = proofWorld();

    $response = proofNear($w['worker'], $w['task'])->assertOk();

    $fresh = $w['task']->fresh();
    expect($response->json('data.status'))->toBe('proof_submitted')
        ->and($response->json('data.proof_submitted_at'))->toBe('2026-11-04T07:00:00Z')
        ->and($response->json('data.auto_release_at'))->toBe('2026-11-05T07:00:00Z')
        ->and($fresh->status)->toBe(TaskStatus::ProofSubmitted)
        ->and($fresh->auto_release_at->toIso8601ZuluString())->toBe('2026-11-05T07:00:00Z')
        ->and($fresh->version)->toBe($w['task']->version + 1);
});

it('follows timers.auto_release_hours', function () {
    Carbon::setTestNow('2026-11-04 07:00:00');
    W::setSetting('timers', 'auto_release_hours', 12);
    $w = proofWorld();

    proofNear($w['worker'], $w['task'])->assertOk();

    expect($w['task']->fresh()->auto_release_at->toIso8601ZuluString())->toBe('2026-11-04T19:00:00Z');
});

it('tells the poster when the points release, in Manila time, and writes a system message', function () {
    Carbon::setTestNow('2026-11-04 07:00:00');
    $w = proofWorld();
    W::devices($w['poster'], 1);

    proofNear($w['worker'], $w['task'], ['note' => 'Tapos na po, malinis na.'])->assertOk();

    $notices = A::notices($w['poster'], 'proof_submitted');
    expect($notices)->toHaveCount(1)
        ->and($notices[0]['data']['body'])->toBe('Ben says the work is done. Points release to Ben on Nov 5, 3:00 PM unless you confirm sooner.')
        ->and($notices[0]['data']['task_ulid'])->toBe($w['task']->ulid)
        ->and(W::pushKinds($w['poster']))->toBe(['proof_submitted'])
        ->and(json_encode($notices[0]['data']))->not->toContain('malinis')
        ->and(DB::table('chat_messages')->where('task_id', $w['task']->id)->where('type', 'system')->value('body'))->toBe('Ben reported the work done.');
});

it('needs 1 to 4 after photos when the poster asked for photos (:dataset)', function (int $count, int $status) {
    $w = proofWorld(photosRequired: true);

    $response = proofNear($w['worker'], $w['task'], ['photos' => W::photos($count)]);

    if ($status === 422) {
        AuthFixtures::assertValidationError($response, 'photos');
        expect($w['task']->fresh()->status)->toBe(TaskStatus::InProgress)
            ->and(Storage::disk('proofs')->allFiles())->toBe([]);
    } else {
        $response->assertOk();
        expect(TaskPhoto::query()->where('task_id', $w['task']->id)->where('kind', TaskPhotoKind::Proof)->count())->toBe($count);
    }
})->with([
    'none' => [0, 422],
    'one' => [1, 200],
    'four' => [4, 200],
    'five' => [5, 422],
]);

it('takes 0 to 4 after photos when the poster did not ask for photos (:dataset)', function (int $count, int $status) {
    $w = proofWorld(photosRequired: false);

    $response = proofNear($w['worker'], $w['task'], ['photos' => W::photos($count)]);

    if ($status === 422) {
        AuthFixtures::assertValidationError($response, 'photos');
        expect(Storage::disk('proofs')->allFiles())->toBe([]);
    } else {
        $response->assertOk();
        expect(TaskPhoto::query()->where('task_id', $w['task']->id)->where('kind', TaskPhotoKind::Proof)->count())->toBe($count);
    }
})->with([
    'none' => [0, 200],
    'four' => [4, 200],
    'five' => [5, 422],
]);

it('accepts a proof with nothing at all on a task without required photos', function () {
    $w = proofWorld();

    W::proof($w['worker'], $w['task'])->assertOk();

    expect($w['task']->fresh()->status)->toBe(TaskStatus::ProofSubmitted)
        ->and($w['task']->fresh()->proof_note)->toBeNull()
        ->and($w['task']->fresh()->checkin_flag)->toBeTrue();
});

it('stores the after photos as kind proof under proofs/{ulid}/after/', function () {
    $w = proofWorld(photosRequired: true);

    proofNear($w['worker'], $w['task'], ['photos' => W::photos(2)])->assertOk();

    foreach (TaskPhoto::query()->where('task_id', $w['task']->id)->orderBy('sort')->get() as $i => $row) {
        expect($row->kind)->toBe(TaskPhotoKind::Proof)
            ->and($row->sort)->toBe($i)
            ->and($row->path)->toStartWith("proofs/{$w['task']->ulid}/after/")
            ->and(strlen(pathinfo($row->path, PATHINFO_FILENAME)))->toBe(40);
        Storage::disk('proofs')->assertExists($row->path);
    }
});

it('masks a phone in the note and stores only the masked note', function () {
    $w = proofWorld();

    $response = proofNear($w['worker'], $w['task'], ['note' => 'Tapos na po. Text 0917 000 1234 kung may problema.'])->assertOk();

    expect($w['task']->fresh()->proof_note)->toBe('Tapos na po. Text [number hidden] kung may problema.')
        ->and($response->json('data.work.note'))->toBe('Tapos na po. Text [number hidden] kung may problema.')
        ->and((string) $response->getContent())->not->toContain('1234');
});

it('cuts a masked note that grew past 300 characters back to 300', function () {
    $w = proofWorld();
    $note = str_repeat('a@b.ph ', 42).'salama';

    expect(mb_strlen($note))->toBe(300);

    proofNear($w['worker'], $w['task'], ['note' => $note])->assertOk();

    $stored = (string) $w['task']->fresh()->proof_note;
    expect(mb_strlen($stored))->toBe(TaskService::PROOF_NOTE_MAX)
        ->and($stored)->toStartWith(ContactMasker::EMAIL)
        ->and($stored)->not->toContain('a@b.ph');
});

it('refuses a note with a block word with 422 CONTENT_BLOCKED on note, storing nothing and leaving no file', function () {
    ModerationWord::factory()->create(['word' => 'forbiddenword', 'action' => ModerationAction::Block]);
    $w = proofWorld(photosRequired: true);

    A::assertBlocked(proofNear($w['worker'], $w['task'], ['note' => 'May forbiddenword dito', 'photos' => W::photos(2)]), 'note');

    expect($w['task']->fresh()->status)->toBe(TaskStatus::InProgress)
        ->and($w['task']->fresh()->proof_note)->toBeNull()
        ->and(TaskPhoto::query()->count())->toBe(0)
        ->and(Storage::disk('proofs')->allFiles())->toBe([]);
});

it('refuses a note over 300 characters or with invisible characters with 422 on note (:dataset)', function (string $note) {
    $w = proofWorld();

    AuthFixtures::assertValidationError(proofNear($w['worker'], $w['task'], ['note' => $note]), 'note');
})->with(['301 characters' => str_repeat('a', 301), 'zero-width space' => "Tapos\u{200B}na"]);

it('shows the poster and the worker the work block with the masked note and both photo sets as signed urls', function () {
    $w = proofWorld(photosRequired: true);
    W::workPhotos($w['task'], TaskPhotoKind::Before, 1);
    proofNear($w['worker'], $w['task'], ['note' => 'Tapos na po.', 'photos' => W::photos(2)])->assertOk();

    foreach ([$w['poster'], $w['worker']] as $viewer) {
        $work = W::show($viewer, $w['task'])->assertOk()->json('data.work');

        expect(array_keys($work))->toEqualCanonicalizing(W::WORK_KEYS)
            ->and($work['note'])->toBe('Tapos na po.')
            ->and($work['before_photos'])->toHaveCount(1)
            ->and($work['after_photos'])->toHaveCount(2)
            ->and(array_keys($work['after_photos'][1]))->toEqualCanonicalizing(W::WORK_PHOTO_KEYS)
            ->and($work['after_photos'][1]['url'])->toContain('/work-photos/after/1')->toContain('signature=');
        A::guest()->get($work['after_photos'][1]['url'])->assertOk();
    }
});

it('answers 404 to a not selected applicant and a stranger asking for the task', function () {
    $w = proofWorld();
    $applicant = A::worker();
    A::application($w['task'], $applicant, ['status' => ApplicationStatus::NotSelected]);
    proofNear($w['worker'], $w['task'], ['note' => 'Tapos na po.'])->assertOk();

    assertErrorShape(W::show($applicant, $w['task']), 404, 'NOT_FOUND');
    assertErrorShape(W::show(A::worker(), $w['task']), 404, 'NOT_FOUND');
});

it('updates the poster check-in with the proof distance and keeps a start flag even when the proof is near', function () {
    $w = proofWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['checkin_flag' => true]);
    DB::table('task_locations')->where('task_id', $w['task']->id)->update(['start_distance_m' => 800]);
    [$lat, $lng] = W::nearPin(60, 225);

    $proof = W::proof($w['worker'], $w['task'], ['lat' => $lat, 'lng' => $lng])->assertOk();

    $checkin = W::show($w['poster'], $w['task'])->assertOk()->json('data.checkin');
    expect($checkin['start_distance_m'])->toBe(800)
        ->and($checkin['proof_distance_m'])->toEqualWithDelta(W::expectedDistance($lat, $lng), 1)
        ->and($checkin['flagged'])->toBeTrue()
        ->and($w['task']->fresh()->checkin_flag)->toBeTrue()
        ->and($proof->json('data'))->not->toHaveKey('checkin')
        ->and(W::show($w['worker'], $w['task'])->json('data'))->not->toHaveKey('checkin');
    W::assertPrivate($proof, W::coordinateStrings($lat, $lng), pinAllowed: true, keys: W::TASK_FORBIDDEN_KEYS);
    expect((float) DB::table('task_locations')->where('task_id', $w['task']->id)->selectRaw('ST_Latitude(proof_location) AS lat')->value('lat'))->toEqualWithDelta($lat, 0.000001);
});

it('flags a proof check-in 650 m from the pin', function () {
    $w = proofWorld();

    proofNear($w['worker'], $w['task'], [], 650)->assertOk();

    expect($w['task']->fresh()->checkin_flag)->toBeTrue();
});

it('answers a replay with 200, no second notice, no new photos, and deletes the replay files', function () {
    $w = proofWorld(photosRequired: true);
    proofNear($w['worker'], $w['task'], ['photos' => W::photos(1), 'note' => 'Una'])->assertOk();
    $files = Storage::disk('proofs')->allFiles();
    $fresh = $w['task']->fresh();

    $replay = proofNear($w['worker'], $w['task'], ['photos' => W::photos(3), 'note' => 'Ikalawa'])->assertOk();

    expect($replay->json('data.status'))->toBe('proof_submitted')
        ->and($w['task']->fresh()->version)->toBe($fresh->version)
        ->and($w['task']->fresh()->proof_note)->toBe('Una')
        ->and($w['task']->fresh()->auto_release_at->eq($fresh->auto_release_at))->toBeTrue()
        ->and(A::noticeCount($w['poster'], 'proof_submitted'))->toBe(1)
        ->and(TaskPhoto::query()->where('task_id', $w['task']->id)->count())->toBe(1)
        ->and(Storage::disk('proofs')->allFiles())->toBe($files);
});

it('refuses the poster with 403', function () {
    $w = proofWorld();

    assertErrorShape(proofNear($w['poster'], $w['task']), 403, 'FORBIDDEN');
});

it('answers 404 to a stranger and to a worker who is not the current worker', function () {
    $w = proofWorld();

    assertErrorShape(proofNear(A::worker(), $w['task']), 404, 'NOT_FOUND');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::InProgress);
});

it('refuses a proof before the task is started, and after completion, with 409 INVALID_TRANSITION (:dataset)', function (TaskStatus $status) {
    $w = proofWorld();
    DB::table('tasks')->where('id', $w['task']->id)->update(['status' => $status->value]);

    $response = proofNear($w['worker'], $w['task'], ['photos' => W::photos(1)]);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($response->json('errors'))->toBe(['status' => $status->value])
        ->and(Storage::disk('proofs')->allFiles())->toBe([]);
})->with([TaskStatus::Assigned, TaskStatus::Completed, TaskStatus::Disputed, TaskStatus::Cancelled]);

it('moves no points and changes no standing', function () {
    $w = proofWorld();
    $before = WF::state();

    proofNear($w['worker'], $w['task'])->assertOk();

    expect(WF::state())->toBe($before)
        ->and(A::standing($w['worker']))->toBe(100);
});

it('ignores a client-sent auto_release_at, proof_submitted_at or status', function () {
    Carbon::setTestNow('2026-11-04 07:00:00');
    $w = proofWorld();

    proofNear($w['worker'], $w['task'], ['auto_release_at' => '2026-11-04T07:05:00Z', 'proof_submitted_at' => '2020-01-01T00:00:00Z', 'status' => 'completed'])->assertOk();

    $fresh = $w['task']->fresh();
    expect($fresh->status)->toBe(TaskStatus::ProofSubmitted)
        ->and($fresh->auto_release_at->toIso8601ZuluString())->toBe('2026-11-05T07:00:00Z')
        ->and($fresh->proof_submitted_at->toIso8601ZuluString())->toBe('2026-11-04T07:00:00Z');
});

it('re-checks the photo count under the lock against the task choice', function () {
    $w = proofWorld(photosRequired: false);
    DB::table('tasks')->where('id', $w['task']->id)->update(['proof_photos_required' => true]);

    AuthFixtures::assertValidationError(proofNear($w['worker'], $w['task']->fresh()), 'photos');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::InProgress);
});
