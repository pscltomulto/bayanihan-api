<?php

use App\Enums\TaskStatus;
use App\Jobs\AutoReleaseTasks;
use App\Jobs\SendAutoReleaseWarnings;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use App\Services\ChatService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\ImageFixtures;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 6: POST /tasks/{ulid}/dispute ("Report a Problem"). The poster
| opens it from assigned, in_progress or proof_submitted (before
| auto_release_at). The task moves to disputed (version + 1), auto_release_at
| is cleared, the escrow stays locked (no ledger row), the worker is told and
| has timers.dispute_response_hours (24) to answer; an admin decides within
| timers.dispute_hours (72) in Phase 8.
*/

beforeEach(fn () => R::boot('tasks.dispute', 'disputes.show'));

/**
 * Ana's 300-point task with Ben's proof submitted 3 hours ago.
 *
 * @return array{poster: User, worker: User, task: Task}
 */
function disputeWorld(string $state = 'proof_submitted'): array
{
    [$poster, $worker] = R::pair();
    $attributes = ['title' => R::TITLE];
    $task = match ($state) {
        'assigned' => W::assigned($poster, $worker, $attributes),
        'in_progress' => W::started($poster, $worker, $attributes),
        default => W::proofSubmitted($poster, $worker, $attributes),
    };

    if ($state === 'proof_submitted') {
        test()->travel(3)->hours();
    }

    return ['poster' => $poster, 'worker' => $worker, 'task' => $task->fresh()];
}

it('opens a dispute from proof_submitted 3 hours after the proof: 201 with exactly the dispute keys', function () {
    $w = disputeWorld();
    $this->freezeSecond();

    $response = R::dispute($w['poster'], $w['task'], ['photos' => W::photos(1)]);

    $response->assertCreated();
    $data = $response->json('data');
    $row = DB::table('disputes')->where('task_id', $w['task']->id)->sole();
    expect(array_keys($data))->toEqualCanonicalizing(R::DISPUTE_KEYS)
        ->and($data['ulid'])->toBe($row->ulid)
        ->and($data['task_ulid'])->toBe($w['task']->ulid)
        ->and($data['reason'])->toBe('poor_quality')
        ->and($data['status'])->toBe('awaiting_response')
        ->and($data['opened_by'])->toBe('poster')
        ->and($data['statements'])->toBe(['poster' => R::STATEMENT, 'worker' => null])
        ->and($data['evidence']['poster'])->toHaveCount(1)
        ->and($data['evidence']['worker'])->toBe([])
        ->and(array_keys($data['evidence']['poster'][0]))->toEqualCanonicalizing(R::EVIDENCE_KEYS)
        ->and($data['response_due_at'])->toBe(now()->addHours(24)->utc()->toIso8601ZuluString())
        ->and($data['decision_due_at'])->toBe(now()->addHours(72)->utc()->toIso8601ZuluString())
        ->and($data['outcome'])->toBeNull()
        ->and($data['worker_share'])->toBeNull()
        ->and($data['admin_note'])->toBeNull()
        ->and($data['resolved_at'])->toBeNull()
        ->and($data['created_at'])->toBe(now()->utc()->toIso8601ZuluString());
    W::assertPrivate($response, keys: R::TRUST_FORBIDDEN_KEYS);
});

it('stores the dispute as awaiting_response, opened by the poster, with the due times from the settings', function () {
    $w = disputeWorld();
    $this->freezeSecond();

    R::dispute($w['poster'], $w['task'], ['reason' => 'not_done'])->assertCreated();

    $row = DB::table('disputes')->sole();
    expect((int) $row->opened_by)->toBe($w['poster']->id)
        ->and($row->reason)->toBe('not_done')
        ->and($row->status)->toBe('awaiting_response')
        ->and($row->statement_poster)->toBe(R::STATEMENT)
        ->and($row->statement_worker)->toBeNull()
        ->and(Carbon::parse($row->response_due_at)->equalTo(now()->addHours(24)))->toBeTrue()
        ->and(Carbon::parse($row->decision_due_at)->equalTo(now()->addHours(72)))->toBeTrue()
        ->and($row->outcome)->toBeNull()
        ->and($row->resolved_at)->toBeNull();
});

it('follows timers.dispute_response_hours and timers.dispute_hours', function () {
    W::setSetting('timers', 'dispute_response_hours', 12);
    W::setSetting('timers', 'dispute_hours', 48);
    $w = disputeWorld();
    $this->freezeSecond();

    R::dispute($w['poster'], $w['task'])->assertCreated();

    $row = DB::table('disputes')->sole();
    expect(Carbon::parse($row->response_due_at)->equalTo(now()->addHours(12)))->toBeTrue()
        ->and(Carbon::parse($row->decision_due_at)->equalTo(now()->addHours(48)))->toBeTrue();
});

it('moves the task to disputed with version + 1 and auto_release_at cleared', function () {
    $w = disputeWorld();

    R::dispute($w['poster'], $w['task'])->assertCreated();

    $fresh = $w['task']->fresh();
    expect($fresh->status)->toBe(TaskStatus::Disputed)
        ->and($fresh->version)->toBe($w['task']->version + 1)
        ->and($fresh->auto_release_at)->toBeNull()
        ->and($fresh->worker_id)->toBe($w['worker']->id);
    R::assertTaskTrustInvariants($fresh);
});

it('moves no points: no ledger row, the poster keeps 300 locked and the worker has nothing', function () {
    $w = disputeWorld();
    $before = WF::state();

    R::dispute($w['poster'], $w['task'])->assertCreated();

    expect(WF::state())->toBe($before)
        ->and(WF::wallet($w['poster'])->locked)->toBe(300)
        ->and(WF::wallet($w['worker'])->available)->toBe(0)
        ->and(W::settleGroups($w['task']))->toBe(0)
        ->and(A::standing($w['poster']))->toBe(100)
        ->and(A::standing($w['worker']))->toBe(100);
});

it('counts the dispute in the poster\'s disputes_opened', function () {
    $w = disputeWorld();
    expect(R::disputesOpened($w['poster']))->toBe(0);

    R::dispute($w['poster'], $w['task'])->assertCreated();

    expect(R::disputesOpened($w['poster']))->toBe(1)
        ->and(R::disputesOpened($w['worker']))->toBe(0);
});

it('tells the worker with dispute_opened, row and push, naming the task and the Manila due time, never the statement', function () {
    $w = disputeWorld();
    W::devices($w['worker'], 2);
    $this->freezeSecond();

    R::dispute($w['poster'], $w['task'])->assertCreated();

    $notices = A::notices($w['worker'], 'dispute_opened');
    $due = now()->addHours(24)->setTimezone('Asia/Manila')->format('M j, g:i A');
    expect($notices)->toHaveCount(1)
        ->and($notices[0]['data']['task_ulid'])->toBe($w['task']->ulid)
        ->and($notices[0]['data']['body'])->toContain('Ana')
        ->toContain(R::TITLE)
        ->toContain($due)
        ->and(W::pushKinds($w['worker']))->toBe(['dispute_opened', 'dispute_opened'])
        ->and(A::noticeCount($w['poster']))->toBe(0)
        ->and(R::noticeText($w['worker']))->not->toContain('mantsa')
        ->not->toContain(R::STATEMENT);
});

it('writes the system message in the chat of the pairing', function () {
    $w = disputeWorld();

    R::dispute($w['poster'], $w['task'])->assertCreated();

    $system = DB::table('chat_messages')->where('task_id', $w['task']->id)->where('type', 'system')->sole();
    expect($system->body)->toBe('Ana reported a problem. The points stay on hold until Bayanihan reviews it.')
        ->and($system->sender_id)->toBeNull()
        ->and((int) $system->worker_id)->toBe($w['worker']->id);
});

it('opens a dispute from :dataset too (Q5)', function (string $state) {
    $w = disputeWorld($state);

    R::dispute($w['poster'], $w['task'], ['reason' => 'no_show'])->assertCreated();

    expect($w['task']->fresh()->status)->toBe(TaskStatus::Disputed)
        ->and($w['task']->fresh()->version)->toBe($w['task']->version + 1);
    R::assertTaskTrustInvariants($w['task']);
})->with(['assigned', 'in_progress']);

it('refuses a task that is :dataset with 409 INVALID_TRANSITION and stores nothing', function (string $status) {
    $w = disputeWorld('assigned');
    DB::table('tasks')->where('id', $w['task']->id)->update(['status' => $status]);

    $response = R::dispute($w['poster'], $w['task'], ['photos' => W::photos(1)]);

    assertErrorShape($response, 409, 'INVALID_TRANSITION');
    expect($response->json('errors'))->toBe(['status' => $status])
        ->and(DB::table('disputes')->count())->toBe(0)
        ->and(DB::table('dispute_evidence')->count())->toBe(0)
        ->and(Storage::disk('proofs')->allFiles())->toBe([]);
})->with(['completed', 'cancelled']);

it('refuses an open task with 409 INVALID_TRANSITION', function () {
    $task = A::lockedTask(T::poster(1000));

    assertErrorShape(R::dispute($task->poster, $task), 409, 'INVALID_TRANSITION');
    expect(DB::table('disputes')->count())->toBe(0);
});

it('refuses proof_submitted 1 second after auto_release_at with 409 DISPUTE_WINDOW_CLOSED, and the next auto-release completes it', function () {
    $w = disputeWorld();
    $at = now()->subSecond()->startOfSecond();
    DB::table('tasks')->where('id', $w['task']->id)->update(['auto_release_at' => $at]);

    $response = R::dispute($w['poster'], $w['task'], ['photos' => W::photos(1)]);

    assertErrorShape($response, 409, 'DISPUTE_WINDOW_CLOSED');
    expect($response->json('errors'))->toBe(['auto_release_at' => $at->copy()->utc()->toIso8601ZuluString()])
        ->and(DB::table('disputes')->count())->toBe(0)
        ->and(Storage::disk('proofs')->allFiles())->toBe([])
        ->and($w['task']->fresh()->status)->toBe(TaskStatus::ProofSubmitted);

    app()->call([new AutoReleaseTasks, 'handle']);

    expect($w['task']->fresh()->status)->toBe(TaskStatus::Completed)
        ->and(W::settleGroups($w['task']))->toBe(1);
});

it('lets neither the auto-release nor the warning job touch a disputed task', function () {
    $w = disputeWorld();
    R::dispute($w['poster'], $w['task'])->assertCreated();
    $version = $w['task']->fresh()->version;
    $this->travel(2)->days();

    app()->call([new SendAutoReleaseWarnings, 'handle']);
    app()->call([new AutoReleaseTasks, 'handle']);

    $fresh = $w['task']->fresh();
    expect($fresh->status)->toBe(TaskStatus::Disputed)
        ->and($fresh->version)->toBe($version)
        ->and($fresh->completed_at)->toBeNull()
        ->and(W::settleGroups($fresh))->toBe(0)
        ->and(A::noticeCount(null, 'auto_release_soon'))->toBe(0)
        ->and(A::noticeCount(null, 'completed'))->toBe(0)
        ->and(WF::wallet($w['poster'])->locked)->toBe(300);
    R::assertTaskTrustInvariants($fresh);
});

it('refuses confirm on a disputed task with 409 INVALID_TRANSITION and pays nothing', function () {
    $w = disputeWorld();
    R::dispute($w['poster'], $w['task'])->assertCreated();

    assertErrorShape(W::confirm($w['poster'], $w['task']), 409, 'INVALID_TRANSITION');
    expect(W::settleGroups($w['task']))->toBe(0);
});

it('refuses the proof on a task disputed from in_progress with 409 INVALID_TRANSITION', function () {
    $w = disputeWorld('in_progress');
    R::dispute($w['poster'], $w['task'])->assertCreated();

    assertErrorShape(W::proof($w['worker'], $w['task'], ['note' => 'Tapos na po']), 409, 'INVALID_TRANSITION');
    expect($w['task']->fresh()->status)->toBe(TaskStatus::Disputed);
});

it('refuses a start on a task disputed from assigned with 409 INVALID_TRANSITION', function () {
    $w = disputeWorld('assigned');
    R::dispute($w['poster'], $w['task'], ['reason' => 'no_show'])->assertCreated();

    assertErrorShape(W::startNear($w['worker'], $w['task']), 409, 'INVALID_TRANSITION');
    expect($w['task']->fresh()->started_at)->toBeNull();
});

it('refuses the worker dropping out of a disputed task with 409 INVALID_TRANSITION and releases nobody', function () {
    $w = disputeWorld('assigned');
    R::dispute($w['poster'], $w['task'], ['reason' => 'no_show'])->assertCreated();

    assertErrorShape(A::dropout($w['worker'], $w['task']), 409, 'INVALID_TRANSITION');
    expect($w['task']->fresh()->worker_id)->toBe($w['worker']->id)
        ->and(TaskReleasedWorker::query()->count())->toBe(0)
        ->and(A::standing($w['worker']))->toBe(100);
});

it('keeps the chat open for both sides during a dispute', function () {
    $w = disputeWorld();
    R::dispute($w['poster'], $w['task'])->assertCreated();
    $this->travel(10)->days();

    W::say($w['poster'], $w['task'], 'Paki-ayos po')->assertCreated();
    W::say($w['worker'], $w['task'], 'Sige po')->assertCreated();

    expect(app(ChatService::class)->lockedAt($w['task']->fresh()))->toBeNull()
        ->and(W::messages($w['poster'], $w['task'])->assertOk()->json('meta.locked_at'))->toBeNull();
});

it('answers a second dispute by the same poster with 200 and the same dispute, no second notice, and deletes the replay files', function () {
    $w = disputeWorld();
    $first = R::dispute($w['poster'], $w['task'], ['photos' => W::photos(1)])->assertCreated();
    $files = Storage::disk('proofs')->allFiles();
    $version = $w['task']->fresh()->version;

    $second = R::dispute($w['poster'], $w['task'], ['reason' => 'not_done', 'statement' => 'Iba na ang sinasabi ko ngayon.', 'photos' => W::photos(2)]);

    $second->assertOk();
    expect($second->json('data.ulid'))->toBe($first->json('data.ulid'))
        ->and($second->json('data.reason'))->toBe('poor_quality')
        ->and(DB::table('disputes')->count())->toBe(1)
        ->and(DB::table('dispute_evidence')->count())->toBe(1)
        ->and(Storage::disk('proofs')->allFiles())->toBe($files)
        ->and(A::noticeCount($w['worker'], 'dispute_opened'))->toBe(1)
        ->and(R::disputesOpened($w['poster']))->toBe(1)
        ->and($w['task']->fresh()->version)->toBe($version)
        ->and(DB::table('chat_messages')->where('task_id', $w['task']->id)->where('type', 'system')->count())->toBe(1);
});

it('refuses a new dispute on a completed task whose dispute was resolved with 409', function () {
    [$poster, $worker] = R::pair();
    $task = R::completed($poster, $worker);
    R::resolvedDispute($task);

    assertErrorShape(R::dispute($poster, $task), 409, 'INVALID_TRANSITION');
    expect(DB::table('disputes')->count())->toBe(1);
});

it('refuses the worker with 403 FORBIDDEN (Q6)', function () {
    $w = disputeWorld();

    assertErrorShape(R::dispute($w['worker'], $w['task']), 403, 'FORBIDDEN');
    expect(DB::table('disputes')->count())->toBe(0)
        ->and($w['task']->fresh()->status)->toBe(TaskStatus::ProofSubmitted);
});

it('answers 404 to a stranger, a released worker and an unknown task', function () {
    $w = disputeWorld();
    $released = A::worker();
    TaskReleasedWorker::factory()->create(['task_id' => $w['task']->id, 'worker_id' => $released->id]);

    assertErrorShape(R::dispute(A::worker(), $w['task']), 404, 'NOT_FOUND');
    assertErrorShape(R::dispute($released, $w['task']), 404, 'NOT_FOUND');
    assertErrorShape(R::dispute($w['poster'], '01JBF6Q2M8R4T6V8X0Z2B4D6F8'), 404, 'NOT_FOUND');
    expect(DB::table('disputes')->count())->toBe(0);
});

it('refuses a suspended poster with 403 ACCOUNT_SUSPENDED', function () {
    $w = disputeWorld();
    R::suspend($w['poster']);

    assertErrorShape(R::dispute($w['poster'], $w['task']), 403, 'ACCOUNT_SUSPENDED');
    expect(DB::table('disputes')->count())->toBe(0);
});

it('refuses a reason outside the six with 422 on reason (:dataset)', function (mixed $reason) {
    $w = disputeWorld();

    AuthFixtures::assertValidationError(R::dispute($w['poster'], $w['task'], ['reason' => $reason]), 'reason');
})->with(['angry', '', 'POOR_QUALITY']);

it('accepts each of the six reasons (:dataset)', function (string $reason) {
    $w = disputeWorld();

    R::dispute($w['poster'], $w['task'], ['reason' => $reason])->assertCreated();

    expect(DB::table('disputes')->value('reason'))->toBe($reason);
})->with(['not_done', 'poor_quality', 'no_show', 'wrong_task', 'unsafe', 'other']);

it('refuses a missing statement, 9 or 1001 characters or invisible characters with 422 on statement (:dataset)', function (?string $statement) {
    $w = disputeWorld();
    $body = ['reason' => 'poor_quality', 'photos' => W::photos(1)] + ($statement === null ? [] : ['statement' => $statement]);

    AuthFixtures::assertValidationError(R::dispute($w['poster'], $w['task'], $body, defaults: false), 'statement');
    expect(DB::table('disputes')->count())->toBe(0)
        ->and(Storage::disk('proofs')->allFiles())->toBe([]);
})->with([
    'missing' => null,
    '9 characters' => str_repeat('a', 9),
    '1001 characters' => str_repeat('a', 1001),
    'zero-width space' => "Hindi malinis\u{200B} ang kotse",
]);

it('accepts statements of 10 and 1000 characters', function (int $length) {
    $w = disputeWorld();

    R::dispute($w['poster'], $w['task'], ['statement' => str_repeat('a', $length)])->assertCreated();
})->with([10, 1000]);

it('refuses a statement with a block word with 422 CONTENT_BLOCKED, storing nothing and leaving no file', function () {
    R::blockWord();
    $w = disputeWorld();

    A::assertBlocked(R::dispute($w['poster'], $w['task'], ['statement' => 'Ang '.R::BLOCK_WORD.' ng ginawa niya', 'photos' => W::photos(2)]), 'statement');

    expect(DB::table('disputes')->count())->toBe(0)
        ->and(DB::table('dispute_evidence')->count())->toBe(0)
        ->and(Storage::disk('proofs')->allFiles())->toBe([])
        ->and($w['task']->fresh()->status)->toBe(TaskStatus::ProofSubmitted)
        ->and(A::noticeCount($w['worker']))->toBe(0);
});

it('stores the statement with contacts masked', function () {
    $w = disputeWorld();

    $response = R::dispute($w['poster'], $w['task'], ['statement' => 'Tawagan mo ako sa 09171234567 para ayusin'])->assertCreated();

    expect(DB::table('disputes')->value('statement_poster'))->toBe('Tawagan mo ako sa [number hidden] para ayusin')
        ->and($response->json('data.statements.poster'))->toBe('Tawagan mo ako sa [number hidden] para ayusin')
        ->and((string) $response->getContent())->not->toContain('09171234567');
});

it('stores 0 to 4 photos as evidence of the poster on the proofs disk under disputes/{task ulid} (:dataset)', function (int $count) {
    $w = disputeWorld();

    R::dispute($w['poster'], $w['task'], ['photos' => W::photos($count)])->assertCreated();

    $rows = DB::table('dispute_evidence')->get();
    expect($rows)->toHaveCount($count);

    foreach ($rows as $row) {
        expect((int) $row->user_id)->toBe($w['poster']->id)
            ->and(strlen($row->ulid))->toBe(26)
            ->and($row->path)->toStartWith("proofs/disputes/{$w['task']->ulid}/")
            ->and($row->path)->toEndWith('.jpg')
            ->and(strlen(pathinfo($row->path, PATHINFO_FILENAME)))->toBe(40);
        Storage::disk('proofs')->assertExists($row->path);
    }

    expect(Storage::disk('public')->allFiles())->toBe([])
        ->and(Storage::disk('chat')->allFiles())->toBe([])
        ->and(Storage::disk('applications')->allFiles())->toBe([]);
})->with([0, 1, 4]);

it('refuses 5 photos with 422 on photos and leaves no file or row', function () {
    $w = disputeWorld();

    AuthFixtures::assertValidationError(R::dispute($w['poster'], $w['task'], ['photos' => W::photos(5)]), 'photos');

    expect(DB::table('disputes')->count())->toBe(0)
        ->and(Storage::disk('proofs')->allFiles())->toBe([]);
});

it('follows limits.max_dispute_photos', function () {
    A::setLimit('max_dispute_photos', 2);
    $w = disputeWorld();

    AuthFixtures::assertValidationError(R::dispute($w['poster'], $w['task'], ['photos' => W::photos(3)]), 'photos');
});

it('refuses a photo that is not an image with 422 on the item', function () {
    $w = disputeWorld();

    AuthFixtures::assertValidationError(R::dispute($w['poster'], $w['task'], ['photos' => [UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf')]]), 'photos.0');
    expect(Storage::disk('proofs')->allFiles())->toBe([]);
});

it('stores evidence photos without EXIF GPS', function () {
    $w = disputeWorld();

    R::dispute($w['poster'], $w['task'], ['photos' => [ImageFixtures::jpegWithGps()]])->assertCreated();

    $stored = Storage::disk('proofs')->path((string) DB::table('dispute_evidence')->value('path'));
    $exif = @exif_read_data($stored);
    expect(is_array($exif) ? $exif : [])->not->toHaveKey('GPSLatitude');
});

it('accepts a JSON body without photos', function () {
    $w = disputeWorld();

    A::call($w['poster'], 'POST', '/api/v1/tasks/'.$w['task']->ulid.'/dispute', R::disputeBody())->assertCreated();
});

it('ignores client-sent status, opened_by, response_due_at and decision_due_at', function () {
    $w = disputeWorld();
    $this->freezeSecond();

    R::dispute($w['poster'], $w['task'], ['status' => 'resolved', 'opened_by' => $w['worker']->id, 'response_due_at' => '2020-01-01T00:00:00Z', 'decision_due_at' => '2020-01-01T00:00:00Z', 'outcome' => 'refund_poster'])->assertCreated();

    $row = DB::table('disputes')->sole();
    expect($row->status)->toBe('awaiting_response')
        ->and((int) $row->opened_by)->toBe($w['poster']->id)
        ->and($row->outcome)->toBeNull()
        ->and(Carbon::parse($row->response_due_at)->equalTo(now()->addHours(24)))->toBeTrue()
        ->and(Carbon::parse($row->decision_due_at)->equalTo(now()->addHours(72)))->toBeTrue();
});

it('shows the task\'s dispute summary to both parties and null to a non-party of an open task', function () {
    $w = disputeWorld();
    $ulid = R::dispute($w['poster'], $w['task'])->assertCreated()->json('data.ulid');

    foreach ([$w['poster'], $w['worker']] as $viewer) {
        $summary = W::show($viewer, $w['task'])->assertOk()->json('data.dispute');
        expect(array_keys($summary))->toEqualCanonicalizing(R::DISPUTE_SUMMARY_KEYS)
            ->and($summary['ulid'])->toBe($ulid)
            ->and($summary['status'])->toBe('awaiting_response')
            ->and($summary['reason'])->toBe('poor_quality')
            ->and($summary['opened_by'])->toBe('poster');
    }

    expect(W::show($w['poster'], $w['task'])->json('data.auto_release_at'))->toBeNull()
        ->and(W::show($w['poster'], $w['task'])->json('data.status'))->toBe('disputed');
});
