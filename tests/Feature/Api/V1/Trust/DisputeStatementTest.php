<?php

use App\Enums\TaskStatus;
use App\Models\Dispute;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 7: POST /disputes/{ulid}/statement. The side that did not open
| the dispute (the worker under Q6) files one statement, optionally with
| photos; the dispute moves from awaiting_response to open (Q8). Each side
| gives one statement, late statements are accepted until resolved.
*/

beforeEach(fn () => R::boot('disputes.show', 'disputes.statement', 'disputes.evidence.store', 'disputes.evidence.show'));

/**
 * A proof-submitted task Ana disputed (row inserted directly).
 *
 * @return array{poster: User, worker: User, task: Task, dispute: Dispute}
 */
function statementWorld(): array
{
    [$poster, $worker] = R::pair();
    $task = W::proofSubmitted($poster, $worker, ['title' => R::TITLE]);
    $dispute = R::disputeRow($task);

    return ['poster' => $poster, 'worker' => $worker, 'task' => $task->fresh(), 'dispute' => $dispute];
}

const WORKER_STATEMENT = 'Nilinis ko po ang buong kotse, loob at labas, may litrato po ako.';

it('files the worker\'s statement with 2 photos: 200, the dispute keys, and the dispute is open', function () {
    $w = statementWorld();

    $response = R::statement($w['worker'], $w['dispute'], ['statement' => WORKER_STATEMENT, 'photos' => W::photos(2)]);

    $response->assertOk();
    $data = $response->json('data');
    expect(array_keys($data))->toEqualCanonicalizing(R::DISPUTE_KEYS)
        ->and($data['status'])->toBe('open')
        ->and($data['statements'])->toBe(['poster' => R::STATEMENT, 'worker' => WORKER_STATEMENT])
        ->and($data['evidence']['worker'])->toHaveCount(2)
        ->and($data['opened_by'])->toBe('poster');

    $row = DB::table('disputes')->where('id', $w['dispute']->id)->first();
    expect($row->status)->toBe('open')
        ->and($row->statement_worker)->toBe(WORKER_STATEMENT)
        ->and($row->statement_poster)->toBe(R::STATEMENT)
        ->and(DB::table('dispute_evidence')->where('dispute_id', $w['dispute']->id)->where('user_id', $w['worker']->id)->count())->toBe(2);

    foreach (DB::table('dispute_evidence')->pluck('path') as $path) {
        expect($path)->toStartWith("proofs/disputes/{$w['task']->ulid}/");
        Storage::disk('proofs')->assertExists($path);
    }
});

it('lets the poster read the worker\'s statement and see the open status in the task summary', function () {
    $w = statementWorld();
    R::statement($w['worker'], $w['dispute'], ['statement' => WORKER_STATEMENT])->assertOk();

    $dispute = R::showDispute($w['poster'], $w['dispute'])->assertOk()->json('data');
    $summary = W::show($w['poster'], $w['task'])->assertOk()->json('data.dispute');

    expect($dispute['statements']['worker'])->toBe(WORKER_STATEMENT)
        ->and($dispute['status'])->toBe('open')
        ->and($summary['status'])->toBe('open');
});

it('changes neither the task status, its version nor any money or standing', function () {
    $w = statementWorld();
    $before = WF::state();

    R::statement($w['worker'], $w['dispute'], ['statement' => WORKER_STATEMENT])->assertOk();

    expect($w['task']->fresh()->status)->toBe(TaskStatus::Disputed)
        ->and($w['task']->fresh()->version)->toBe($w['task']->version)
        ->and(WF::state())->toBe($before)
        ->and(A::standing($w['worker']))->toBe(100)
        ->and(A::noticeCount($w['poster']))->toBe(0);
    R::assertTaskTrustInvariants($w['task']);
});

it('refuses a second statement by the worker with 409 STATEMENT_ALREADY_GIVEN, keeping the first and deleting the new files', function () {
    $w = statementWorld();
    R::statement($w['worker'], $w['dispute'], ['statement' => WORKER_STATEMENT, 'photos' => W::photos(1)])->assertOk();
    $files = Storage::disk('proofs')->allFiles();

    $response = R::statement($w['worker'], $w['dispute'], ['statement' => 'Binago ko po ang sinabi ko kanina.', 'photos' => W::photos(1)]);

    assertErrorShape($response, 409, 'STATEMENT_ALREADY_GIVEN');
    expect(DB::table('disputes')->value('statement_worker'))->toBe(WORKER_STATEMENT)
        ->and(Storage::disk('proofs')->allFiles())->toBe($files)
        ->and(DB::table('dispute_evidence')->count())->toBe(1);
});

it('refuses a second statement by the poster, who gave one when opening, with 409 STATEMENT_ALREADY_GIVEN', function () {
    $w = statementWorld();

    assertErrorShape(R::statement($w['poster'], $w['dispute'], ['statement' => 'Dagdag ko lang po ito sa reklamo.']), 409, 'STATEMENT_ALREADY_GIVEN');
    expect(DB::table('disputes')->value('statement_poster'))->toBe(R::STATEMENT)
        ->and(DB::table('disputes')->value('status'))->toBe('awaiting_response');
});

it('accepts a late statement after response_due_at (Q8)', function () {
    $w = statementWorld();
    $this->travel(25)->hours();

    R::statement($w['worker'], $w['dispute'], ['statement' => WORKER_STATEMENT])->assertOk();

    expect(DB::table('disputes')->value('status'))->toBe('open');
});

it('refuses a statement on a resolved dispute with 409 DISPUTE_RESOLVED', function () {
    [$poster, $worker] = R::pair();
    $task = R::completed($poster, $worker);
    $dispute = R::resolvedDispute($task);

    assertErrorShape(R::statement($worker, $dispute, ['statement' => WORKER_STATEMENT, 'photos' => W::photos(1)]), 409, 'DISPUTE_RESOLVED');
    expect(DB::table('disputes')->value('statement_worker'))->toBeNull()
        ->and(Storage::disk('proofs')->allFiles())->toBe([]);
});

it('refuses a statement with a block word with 422 CONTENT_BLOCKED, storing nothing and leaving no file', function () {
    R::blockWord();
    $w = statementWorld();

    A::assertBlocked(R::statement($w['worker'], $w['dispute'], ['statement' => 'Ikaw ang '.R::BLOCK_WORD.' dito po', 'photos' => W::photos(2)]), 'statement');

    expect(DB::table('disputes')->value('statement_worker'))->toBeNull()
        ->and(DB::table('disputes')->value('status'))->toBe('awaiting_response')
        ->and(DB::table('dispute_evidence')->count())->toBe(0)
        ->and(Storage::disk('proofs')->allFiles())->toBe([]);
});

it('stores the statement with contacts masked', function () {
    $w = statementWorld();

    R::statement($w['worker'], $w['dispute'], ['statement' => 'Email me ben@example.com po para sa litrato'])->assertOk();

    expect(DB::table('disputes')->value('statement_worker'))->toBe('Email me [email hidden] po para sa litrato');
});

it('refuses a missing statement, 9 or 1001 characters with 422 on statement (:dataset)', function (array $body) {
    $w = statementWorld();

    AuthFixtures::assertValidationError(R::statement($w['worker'], $w['dispute'], $body), 'statement');
    expect(DB::table('disputes')->value('statement_worker'))->toBeNull();
})->with([
    'missing' => [[]],
    '9 characters' => [['statement' => str_repeat('a', 9)]],
    '1001 characters' => [['statement' => str_repeat('a', 1001)]],
]);

it('refuses 5 photos with the statement with 422 on photos', function () {
    $w = statementWorld();

    AuthFixtures::assertValidationError(R::statement($w['worker'], $w['dispute'], ['statement' => WORKER_STATEMENT, 'photos' => W::photos(5)]), 'photos');
    expect(Storage::disk('proofs')->allFiles())->toBe([])
        ->and(DB::table('disputes')->value('statement_worker'))->toBeNull();
});

it('ignores a client-sent status or outcome', function () {
    $w = statementWorld();

    R::statement($w['worker'], $w['dispute'], ['statement' => WORKER_STATEMENT, 'status' => 'resolved', 'outcome' => 'release_worker', 'worker_share' => 300])->assertOk();

    $row = DB::table('disputes')->first();
    expect($row->status)->toBe('open')
        ->and($row->outcome)->toBeNull()
        ->and($row->worker_share)->toBeNull();
});
