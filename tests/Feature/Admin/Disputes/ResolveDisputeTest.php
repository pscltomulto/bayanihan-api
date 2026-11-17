<?php

use App\Enums\ApplicationStatus;
use App\Enums\DisputeOutcome;
use App\Enums\TaskStatus;
use App\Exceptions\Domain\DisputeNotReady;
use App\Models\Dispute;
use App\Models\Task;
use App\Models\User;
use App\Services\DisputeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 6, Q7, Q8: POST /admin/disputes/{ulid}/resolve with outcome
| (release_worker | refund_poster | split), worker_share (split only), note
| (10–1,000 chars, keyword-filtered, shown to both parties) and an optional
| internal_reason (≤ 500, the admin log only).
|
| A ₱500 task (fee 25), poster and worker at standing 90. Expected legs are
| computed here from the 5% / minimum 10 rule:
|   release      worker +475, platform +25, poster locked −500
|   split 300    worker +285 (fee 15), platform +15, poster +200, locked −500
|   refund       poster locked −500, available +500
| Release and split complete the task (completed_by admin, the completion
| effects of a confirm: tasks_done +1, +2 standing to both, ratings open);
| refund cancels it (dispute_refund), no standing change, no ratings.
| disputes_lost +1: the poster on release, the worker on refund, nobody on a
| split. tasks_posted is counted at posting (decision 0006 #21) and does not
| change. The log amount is the points that moved to the winner: the worker
| share on a split, the task points otherwise.
*/

const RESOLVE_NOTE = 'Kulang ang ginawa pero may natapos; hinati namin ang bayad.';

beforeEach(function () {
    $this->push = R::boot();
    [$this->poster, $this->worker] = R::pair(90, 90);
    $this->task = disputedTask($this->poster, $this->worker);
    $this->dispute = R::disputeRow($this->task, ['status' => 'open', 'statement_worker' => 'Natapos ko po ang lahat ng hiniling.']);
    $this->task = $this->task->fresh();
    $this->staff = AF::staff('admin');
    // Rulings need a recent password confirmation since 9b (decision 0009 Q10).
    AF::confirmPassword();
});

function disputedTask(User $poster, User $worker, int $points = 500): Task
{
    $task = T::lockedTask($poster, $points, [
        'status' => TaskStatus::ProofSubmitted, 'worker_id' => $worker->id, 'applications_open' => false,
        'accepted_at' => now()->subDays(2), 'started_at' => now()->subDay(), 'proof_submitted_at' => now()->subHours(3),
        'standing_band' => 2,
    ]);
    A::application($task, $worker, ['status' => ApplicationStatus::Accepted, 'decided_at' => now()->subDays(2)]);

    return $task->fresh();
}

function resolveUrl(Dispute $dispute): string
{
    return "/admin/disputes/{$dispute->ulid}/resolve";
}

function resolveBody(string $outcome, array $overrides = []): array
{
    return $overrides + ['outcome' => $outcome, 'note' => RESOLVE_NOTE] + ($outcome === 'split' ? ['worker_share' => 300] : []);
}

/**
 * @return array{poster_available: int, poster_locked: int, worker: int, platform: int}
 */
function balances(User $poster, User $worker): array
{
    return [
        'poster_available' => WF::wallet($poster)->available,
        'poster_locked' => WF::wallet($poster)->locked,
        'worker' => WF::wallet($worker)->available,
        'platform' => WF::wallet(WF::platform())->available,
    ];
}

/**
 * @param  array<string, int>  $before
 * @return array<string, int>
 */
function deltas(array $before, User $poster, User $worker): array
{
    $after = balances($poster, $worker);

    return array_map(fn (string $key) => $after[$key] - $before[$key], array_combine(array_keys($before), array_keys($before)));
}

// --- the three outcomes --------------------------------------------------------------

it('releases to the worker: worker +475, fee 25, task completed by admin, poster loses the dispute', function () {
    $before = balances($this->poster, $this->worker);

    AF::assertFlashSuccess(AF::post($this->staff, resolveUrl($this->dispute), resolveBody('release_worker')));

    expect(deltas($before, $this->poster, $this->worker))->toBe(['poster_available' => 0, 'poster_locked' => -500, 'worker' => 475, 'platform' => 25])
        ->and(W::settleGroups($this->task))->toBe(1);
    $task = $this->task->fresh();
    expect($task->status)->toBe(TaskStatus::Completed)
        ->and($task->completed_by?->value)->toBe('admin')
        ->and($task->completed_at)->not->toBeNull()
        ->and((int) W::stats($this->poster)->disputes_lost)->toBe(1)
        ->and((int) W::stats($this->worker)->disputes_lost)->toBe(0);
    W::assertGroupsBalanced($task);
    W::assertLedgerClean();
});

it('splits 300 of 500: worker +285, fee 15 on the share, poster +200 back, nobody loses the dispute', function () {
    $before = balances($this->poster, $this->worker);

    AF::assertFlashSuccess(AF::post($this->staff, resolveUrl($this->dispute), resolveBody('split')));

    expect(deltas($before, $this->poster, $this->worker))->toBe(['poster_available' => 200, 'poster_locked' => -500, 'worker' => 285, 'platform' => 15])
        ->and(W::settleGroups($this->task))->toBe(1)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::Completed)
        ->and($this->task->fresh()->completed_by?->value)->toBe('admin')
        ->and($this->dispute->fresh()->worker_share)->toBe(300)
        ->and((int) W::stats($this->poster)->disputes_lost)->toBe(0)
        ->and((int) W::stats($this->worker)->disputes_lost)->toBe(0);
    W::assertGroupsBalanced($this->task);
    W::assertLedgerClean();
});

it('refunds the poster: all 500 back to available, task cancelled as dispute_refund, worker loses the dispute', function () {
    $before = balances($this->poster, $this->worker);

    AF::assertFlashSuccess(AF::post($this->staff, resolveUrl($this->dispute), resolveBody('refund_poster')));

    expect(deltas($before, $this->poster, $this->worker))->toBe(['poster_available' => 500, 'poster_locked' => -500, 'worker' => 0, 'platform' => 0])
        ->and(W::settleGroups($this->task))->toBe(1);
    $task = $this->task->fresh();
    expect($task->status)->toBe(TaskStatus::Cancelled)
        ->and($task->cancel_reason?->value)->toBe('dispute_refund')
        ->and($task->cancelled_at)->not->toBeNull()
        ->and((int) W::stats($this->worker)->disputes_lost)->toBe(1)
        ->and((int) W::stats($this->poster)->disputes_lost)->toBe(0);
    W::assertLedgerClean();
});

it('applies the completion effects on release and split: tasks_done +1, +2 standing to both, tasks_posted unchanged (:dataset)', function (string $outcome) {
    $posted = (int) W::stats($this->poster)->tasks_posted;
    $done = (int) W::stats($this->worker)->tasks_done;

    AF::post($this->staff, resolveUrl($this->dispute), resolveBody($outcome))->assertRedirect();

    expect(A::standing($this->poster))->toBe(92)
        ->and(A::standing($this->worker))->toBe(92)
        ->and((int) W::stats($this->worker)->tasks_done)->toBe($done + 1)
        ->and((int) W::stats($this->poster)->tasks_posted)->toBe($posted)
        ->and(W::categoryDone($this->worker))->toBe(1);
})->with(['release_worker', 'split']);

it('changes no standing and no counters on a refund', function () {
    $done = (int) W::stats($this->worker)->tasks_done;

    AF::post($this->staff, resolveUrl($this->dispute), resolveBody('refund_poster'))->assertRedirect();

    expect(A::standing($this->poster))->toBe(90)
        ->and(A::standing($this->worker))->toBe(90)
        ->and((int) W::stats($this->worker)->tasks_done)->toBe($done);
});

it('opens ratings after a release or split (:dataset)', function (string $outcome) {
    AF::post($this->staff, resolveUrl($this->dispute), resolveBody($outcome))->assertRedirect();

    R::rate($this->poster, $this->task, 4)->assertCreated();
    R::rate($this->worker, $this->task, 5)->assertCreated();
})->with(['release_worker', 'split']);

it('opens no ratings after a refund', function () {
    AF::post($this->staff, resolveUrl($this->dispute), resolveBody('refund_poster'))->assertRedirect();

    expect(R::rate($this->poster, $this->task, 4)->status())->toBe(409)
        ->and(DB::table('ratings')->count())->toBe(0);
});

it('records the ruling on the dispute and tells both parties with the note (:dataset)', function (string $outcome) {
    W::devices($this->poster, 1);

    AF::post($this->staff, resolveUrl($this->dispute), resolveBody($outcome))->assertRedirect();

    $dispute = $this->dispute->fresh();
    expect($dispute->status->value)->toBe('resolved')
        ->and($dispute->outcome?->value)->toBe($outcome)
        ->and($dispute->admin_user_id)->toBe($this->staff->id)
        ->and($dispute->admin_note)->toBe(RESOLVE_NOTE)
        ->and($dispute->resolved_at)->not->toBeNull()
        ->and(A::noticeCount($this->poster, 'dispute_resolved'))->toBe(1)
        ->and(A::noticeCount($this->worker, 'dispute_resolved'))->toBe(1)
        ->and(R::noticeText($this->poster))->toContain(RESOLVE_NOTE)
        ->and(R::noticeText($this->worker))->toContain(RESOLVE_NOTE)
        ->and(W::pushKinds($this->poster))->toContain('dispute_resolved');
})->with(['release_worker', 'refund_poster', 'split']);

it('adds a system message to the task chat', function () {
    $before = DB::table('chat_messages')->where('task_id', $this->task->id)->whereNull('sender_id')->count();

    AF::post($this->staff, resolveUrl($this->dispute), resolveBody('release_worker'))->assertRedirect();

    expect(DB::table('chat_messages')->where('task_id', $this->task->id)->whereNull('sender_id')->count())->toBe($before + 1);
});

it('shows the outcome and the note to both parties on the API, never the internal reason', function () {
    AF::post($this->staff, resolveUrl($this->dispute), resolveBody('split', ['internal_reason' => 'Photos show half the car washed']))->assertRedirect();

    foreach ([$this->poster, $this->worker] as $party) {
        $response = R::showDispute($party, $this->dispute)->assertOk();
        expect($response->json('data.outcome'))->toBe('split')
            ->and($response->json('data.worker_share'))->toBe(300)
            ->and($response->json('data.admin_note'))->toBe(RESOLVE_NOTE)
            ->and((string) $response->getContent())->not->toContain('half the car washed');
    }
});

it('writes one dispute_resolve log with the amount that moved and the status change (:dataset)', function (string $outcome, int $amount) {
    AF::post($this->staff, resolveUrl($this->dispute), resolveBody($outcome, ['internal_reason' => 'Checked the proof photos']))->assertRedirect();

    $log = AF::assertLogged($this->staff, 'dispute_resolve', $this->dispute, ['status' => 'open'], ['status' => 'resolved', 'outcome' => $outcome], $amount);
    expect($log->reason)->toContain('Checked the proof photos');
})->with([
    'release' => ['release_worker', 500],
    'refund' => ['refund_poster', 500],
    'split' => ['split', 300],
]);

// --- readiness, repeats and state --------------------------------------------------------

it('refuses to rule while the worker can still answer, with the response due time', function () {
    $task = disputedTask($this->poster, A::worker());
    $due = now()->addHours(5)->startOfSecond();
    $dispute = R::disputeRow($task, ['response_due_at' => $due]);
    $before = AF::state();

    AF::assertFlashError(AF::post($this->staff, resolveUrl($dispute), resolveBody('refund_poster')), 'DISPUTE_NOT_READY');

    expect(AF::state())->toBe($before);
});

it('carries the response due time on the DISPUTE_NOT_READY refusal of the service', function () {
    $task = disputedTask($this->poster, A::worker());
    $due = now()->addHours(5)->startOfSecond();
    $dispute = R::disputeRow($task, ['response_due_at' => $due]);

    try {
        app(DisputeService::class)->resolve($this->staff, $dispute, DisputeOutcome::RefundPoster, null, RESOLVE_NOTE);
        test()->fail('Expected DisputeNotReady');
    } catch (DisputeNotReady $e) {
        expect($e->errors())->toBe(['response_due_at' => $due->utc()->toIso8601ZuluString()]);
    }
});

it('rules on an unanswered dispute once its response due time has passed', function () {
    $task = disputedTask($this->poster, A::worker());
    $dispute = R::disputeRow($task, ['response_due_at' => now()->subMinute()]);

    AF::assertFlashSuccess(AF::post($this->staff, resolveUrl($dispute), resolveBody('refund_poster')));

    expect($dispute->fresh()->status->value)->toBe('resolved');
});

it('answers a repeat of the same ruling by the same staff member as done, writing nothing more', function () {
    AF::post($this->staff, resolveUrl($this->dispute), resolveBody('release_worker'))->assertRedirect();
    $before = AF::state();

    AF::assertFlashSuccess(AF::post($this->staff, resolveUrl($this->dispute), resolveBody('release_worker')));

    expect(AF::state())->toBe($before)
        ->and(W::settleGroups($this->task))->toBe(1);
});

it('refuses another ruling on a resolved dispute with DISPUTE_RESOLVED (:dataset)', function (string $who, string $outcome) {
    AF::post($this->staff, resolveUrl($this->dispute), resolveBody('release_worker'))->assertRedirect();
    $before = AF::state();
    $staff = $who === 'same' ? $this->staff : AF::staff('owner');

    AF::assertFlashError(AF::post($staff, resolveUrl($this->dispute), resolveBody($outcome)), 'DISPUTE_RESOLVED');

    expect(AF::state())->toBe($before);
})->with([
    'same staff, other outcome' => ['same', 'refund_poster'],
    'other staff, same outcome' => ['other', 'release_worker'],
]);

it('refuses to rule on a dispute whose task is no longer disputed', function () {
    DB::table('tasks')->where('id', $this->task->id)->update(['status' => TaskStatus::Cancelled->value, 'cancel_reason' => 'mutual']);
    $before = AF::state();

    AF::assertFlashError(AF::post($this->staff, resolveUrl($this->dispute), resolveBody('release_worker')), 'INVALID_TRANSITION');

    expect(AF::state())->toBe($before);
});

it('refuses a release or split when the task has no worker, and still refunds (:dataset)', function (string $outcome) {
    DB::table('tasks')->where('id', $this->task->id)->update(['worker_id' => null]);
    $before = AF::state();

    AF::assertFlashError(AF::post($this->staff, resolveUrl($this->dispute), resolveBody($outcome)), 'INVALID_TRANSITION');
    expect(AF::state())->toBe($before);

    AF::assertFlashSuccess(AF::post($this->staff, resolveUrl($this->dispute), resolveBody('refund_poster')));
})->with(['release_worker', 'split']);

// --- input -----------------------------------------------------------------------------

it('refuses a split share of 0 or of all the points with INVALID_SPLIT (:dataset)', function (int $share) {
    $before = AF::state();

    AF::assertFlashError(AF::post($this->staff, resolveUrl($this->dispute), resolveBody('split', ['worker_share' => $share])), 'INVALID_SPLIT');

    expect(AF::state())->toBe($before);
})->with([0, 500]);

it('accepts split shares of 1 and 499', function (int $share) {
    AF::assertFlashSuccess(AF::post($this->staff, resolveUrl($this->dispute), resolveBody('split', ['worker_share' => $share])));

    expect($this->dispute->fresh()->worker_share)->toBe($share);
    W::assertGroupsBalanced($this->task);
})->with([1, 499]);

it('refuses bad input with a validation error and writes nothing (:dataset)', function (array $body, string $field) {
    $before = AF::state();

    AF::post($this->staff, resolveUrl($this->dispute), $body)->assertSessionHasErrors($field);

    expect(AF::state())->toBe($before);
})->with([
    'unknown outcome' => [['outcome' => 'coin_flip', 'note' => RESOLVE_NOTE], 'outcome'],
    'note of 9 characters' => [['outcome' => 'release_worker', 'note' => '123456789'], 'note'],
    'note over 1,000 characters' => [['outcome' => 'release_worker', 'note' => str_repeat('a', 1001)], 'note'],
    'split without a share' => [['outcome' => 'split', 'note' => RESOLVE_NOTE], 'worker_share'],
    'internal reason over 500' => [['outcome' => 'release_worker', 'note' => RESOLVE_NOTE, 'internal_reason' => str_repeat('a', 501)], 'internal_reason'],
]);

it('refuses a note with a blocked word', function () {
    R::blockWord();
    $before = AF::state();

    AF::assertFlashError(AF::post($this->staff, resolveUrl($this->dispute), resolveBody('release_worker', ['note' => 'Ang '.R::BLOCK_WORD.' na sagot ay mali.'])), 'CONTENT_BLOCKED');

    expect(AF::state())->toBe($before);
});

// --- who may rule ------------------------------------------------------------------------

it('lets the owner rule', function () {
    AF::assertFlashSuccess(AF::post(AF::staff('owner'), resolveUrl($this->dispute), resolveBody('refund_poster')));
});

it('refuses a moderator with 403 and writes nothing', function () {
    $before = AF::state();

    AF::assertForbidden(AF::post(AF::staff('moderator'), resolveUrl($this->dispute), resolveBody('release_worker')));

    expect(AF::state())->toBe($before);
});

it('refuses the moderator inside the service too', function () {
    expect(fn () => app(DisputeService::class)->resolve(AF::staff('moderator'), $this->dispute, DisputeOutcome::ReleaseWorker, null, RESOLVE_NOTE))
        ->toThrow(AuthorizationException::class);
});

it('refuses staff linked to the poster or the worker (:dataset)', function (string $party) {
    $staff = AF::staff('owner', linked: $party === 'poster' ? $this->poster : $this->worker);
    $before = AF::state();

    AF::assertSelfRefused(AF::post($staff, resolveUrl($this->dispute), resolveBody('release_worker')));

    expect(AF::state())->toBe($before);
})->with(['poster', 'worker']);

it('writes nothing for a staff member without 2FA or an inactive one', function () {
    $before = AF::state();

    AF::assertRedirectsToSetup(AF::post(AF::staff('admin', twoFactor: false), resolveUrl($this->dispute), resolveBody('release_worker')));
    AF::assertRedirectsToLogin(AF::post(AF::staff('admin', active: false), resolveUrl($this->dispute), resolveBody('release_worker')));

    expect(AF::state())->toBe($before);
});

it('rolls back the payout, the ruling and the log when the request fails after the log write', function () {
    $before = AF::state();
    AF::failAfterLog();

    AF::post($this->staff, resolveUrl($this->dispute), resolveBody('split'))->assertStatus(500);

    expect(AF::state())->toBe($before)
        ->and(W::settleGroups($this->task))->toBe(0)
        ->and(A::noticeCount(null, 'dispute_resolved'))->toBe(0);
});
