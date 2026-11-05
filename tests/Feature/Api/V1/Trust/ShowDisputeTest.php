<?php

use App\Enums\ApplicationStatus;
use App\Models\Dispute;
use App\Models\Task;
use App\Models\TaskReleasedWorker;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 7: GET /disputes/{ulid} for the task's poster and its current
| worker only: both masked statements and both sides' evidence as signed
| links, grouped by side. Anyone else gets 404 on the dispute's three
| endpoints; a suspended party may still read.
*/

beforeEach(fn () => R::boot('disputes.show', 'disputes.statement', 'disputes.evidence.store'));

/**
 * @return array{poster: User, worker: User, task: Task, dispute: Dispute, applicant: User, released: User}
 */
function showDisputeWorld(): array
{
    [$poster, $worker] = R::pair();
    $task = W::assigned($poster, $worker);
    $applicant = A::worker();
    A::application($task, $applicant, ['status' => ApplicationStatus::NotSelected, 'decided_at' => now()]);
    $released = A::worker();
    TaskReleasedWorker::factory()->create(['task_id' => $task->id, 'worker_id' => $released->id]);
    A::application($task, $released, ['status' => ApplicationStatus::Released, 'decided_at' => now()]);
    DB::table('tasks')->where('id', $task->id)->update(['status' => 'in_progress', 'started_at' => now()]);
    $dispute = R::disputeRow($task->fresh(), ['statement_worker' => 'Ginawa ko po lahat ng hiniling.', 'status' => 'open']);
    R::evidenceRows($dispute, $poster, 2);
    R::evidenceRows($dispute, $worker, 1);

    return ['poster' => $poster, 'worker' => $worker, 'task' => $task->fresh(), 'dispute' => $dispute, 'applicant' => $applicant, 'released' => $released];
}

it('shows both parties the dispute with exactly the keys, both statements and both sides\' evidence', function () {
    $w = showDisputeWorld();

    foreach ([$w['poster'], $w['worker']] as $viewer) {
        $response = R::showDispute($viewer, $w['dispute'])->assertOk();
        $data = $response->json('data');

        expect(array_keys($data))->toEqualCanonicalizing(R::DISPUTE_KEYS)
            ->and($data['ulid'])->toBe($w['dispute']->ulid)
            ->and($data['task_ulid'])->toBe($w['task']->ulid)
            ->and($data['opened_by'])->toBe('poster')
            ->and($data['status'])->toBe('open')
            ->and($data['statements'])->toBe(['poster' => R::STATEMENT, 'worker' => 'Ginawa ko po lahat ng hiniling.'])
            ->and(array_keys($data['evidence']))->toEqualCanonicalizing(['poster', 'worker'])
            ->and($data['evidence']['poster'])->toHaveCount(2)
            ->and($data['evidence']['worker'])->toHaveCount(1);

        foreach ([...$data['evidence']['poster'], ...$data['evidence']['worker']] as $item) {
            expect(array_keys($item))->toEqualCanonicalizing(R::EVIDENCE_KEYS)
                ->and($item['url'])->toContain('signature=');
        }

        W::assertPrivate($response, keys: R::TRUST_FORBIDDEN_KEYS);
        expect((string) $response->getContent())->not->toContain('proofs/disputes');
    }
});

it('uses the evidence ulids from the database', function () {
    $w = showDisputeWorld();

    $data = R::showDispute($w['poster'], $w['dispute'])->assertOk()->json('data.evidence');

    expect(array_column([...$data['poster'], ...$data['worker']], 'ulid'))
        ->toEqualCanonicalizing(DB::table('dispute_evidence')->pluck('ulid')->all());
});

it('answers 404 to a stranger, a not-selected applicant and a released worker on all three dispute endpoints', function () {
    $w = showDisputeWorld();

    foreach ([A::worker(), $w['applicant'], $w['released']] as $user) {
        assertErrorShape(R::showDispute($user, $w['dispute']), 404, 'NOT_FOUND');
        assertErrorShape(R::statement($user, $w['dispute'], ['statement' => 'Ako rin po may sasabihin dito.']), 404, 'NOT_FOUND');
        assertErrorShape(R::evidence($user, $w['dispute'], W::photos(1)), 404, 'NOT_FOUND');
    }

    expect(DB::table('dispute_evidence')->count())->toBe(3);
});

it('answers 404 for an unknown dispute', function () {
    $w = showDisputeWorld();

    assertErrorShape(R::showDispute($w['poster'], '01JBF6Q2M8R4T6V8X0Z2B4D6F8'), 404, 'NOT_FOUND');
});

it('lets a suspended party read the dispute but not write to it', function () {
    $w = showDisputeWorld();
    R::suspend($w['worker']);

    R::showDispute($w['worker'], $w['dispute'])->assertOk();
    assertErrorShape(R::statement($w['worker'], $w['dispute'], ['statement' => 'Ito po ang aking paliwanag.']), 403, 'ACCOUNT_SUSPENDED');
    assertErrorShape(R::evidence($w['worker'], $w['dispute'], W::photos(1)), 403, 'ACCOUNT_SUSPENDED');
});

it('never shows the pin, the landmark or the address in the dispute', function () {
    $w = showDisputeWorld();

    W::assertPrivate(R::showDispute($w['worker'], $w['dispute'])->assertOk(), keys: R::TRUST_FORBIDDEN_KEYS);
});

it('shows a resolved dispute with its outcome to the parties', function () {
    [$poster, $worker] = R::pair();
    $task = R::completed($poster, $worker);
    $dispute = R::disputeRow($task, ['status' => 'resolved', 'outcome' => 'split', 'worker_share' => 150, 'admin_note' => 'Hati po.', 'resolved_at' => now()]);

    $data = R::showDispute($worker, $dispute)->assertOk()->json('data');

    expect($data['status'])->toBe('resolved')
        ->and($data['outcome'])->toBe('split')
        ->and($data['worker_share'])->toBe(150)
        ->and($data['resolved_at'])->not->toBeNull();
});
