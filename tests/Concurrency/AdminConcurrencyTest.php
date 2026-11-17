<?php

use App\Enums\AdminAction;
use App\Enums\ApplicationStatus;
use App\Enums\CashOutStatus;
use App\Enums\TaskModeration;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\AdminUser;
use App\Models\Application;
use App\Models\CashOut;
use App\Models\ModerationWord;
use App\Models\User;
use App\Models\Verification;
use App\Services\Admin\AdminLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\AuthFixtures;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TaskRace;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 10: the 8a races. Admin racers call the console services in
| their own process (task-op.php admin-*); app racers send real API
| requests. TaskRace::overlapping proves they overlapped. Every race ends
| with a balanced ledger, one settle group at most and exactly one admin
| log per change that happened.
|
| Also here, where no test transaction wraps the call: AdminLogger refuses
| to write outside a transaction.
|
| Plan task 18 adds the 8b races: two approvals of one adjustment; approve
| vs reject; a cash-out freeze vs a cash-out debit; a word made a block word
| vs a post using it; two owners deactivating each other (the last-owner
| rule). The 8b ops and the service methods they assume are listed in
| tests/Support/task-op.php.
*/

beforeEach(fn () => R::boot('disputes.statement', 'reports.store'));

function adminOutcomes(array $results): array
{
    $counts = [];

    foreach ($results as $result) {
        $label = $result['ok'] ? 'ok' : (string) $result['code'];
        $counts[$label] = ($counts[$label] ?? 0) + 1;
    }

    ksort($counts);

    return $counts;
}

function adminBody(array $body): string
{
    return base64_encode((string) json_encode($body));
}

function adminReset(): Closure
{
    return fn () => test()->truncateTablesForAllConnections();
}

function raceDispute(string $status = 'open'): array
{
    [$poster, $worker] = R::pair();
    $task = W::proofSubmitted($poster, $worker);
    $dispute = R::disputeRow($task, ['status' => $status, 'response_due_at' => now()->subMinute()] + ($status === 'open' ? ['statement_worker' => 'Tapos na po.'] : []));

    return [$task->fresh(), $dispute, $poster, $worker];
}

function nonViewLogs(?string $action = null): int
{
    $query = DB::table('admin_logs')->where('action', '!=', 'sensitive_view');

    return ($action === null ? $query : $query->where('action', $action))->count();
}

it('refuses to write an admin log outside a transaction', function () {
    $staff = AF::staff('admin');
    $user = User::factory()->create();

    expect(fn () => app(AdminLogger::class)->write($staff, AdminAction::UserWarn, $user, 'Rude messages'))->toThrow(LogicException::class);
    expect(DB::table('admin_logs')->count())->toBe(0);
});

it('lets one of two staff members rule a dispute; the other gets DISPUTE_RESOLVED', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$task, $dispute] = raceDispute();
        $body = adminBody(['outcome' => 'release_worker', 'note' => 'Natapos ang trabaho ayon sa mga larawan.']);

        return [$task, [
            ['admin-resolve', (string) AF::staff('admin')->id, (string) $dispute->id, $body],
            ['admin-resolve', (string) AF::staff('owner')->id, (string) $dispute->id, $body],
        ]];
    }, adminReset());

    expect(adminOutcomes($results))->toBe(['DISPUTE_RESOLVED' => 1, 'ok' => 1])
        ->and(W::settleGroups($context))->toBe(1)
        ->and(nonViewLogs('dispute_resolve'))->toBe(1)
        ->and($context->fresh()->status)->toBe(TaskStatus::Completed);
    R::assertTaskTrustInvariants($context);
    W::assertLedgerClean();
})->repeat(3);

it('answers a double click of the same ruling twice as done, paying once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$task, $dispute] = raceDispute();
        $staff = (string) AF::staff('admin')->id;
        $body = adminBody(['outcome' => 'split', 'worker_share' => 100, 'note' => 'Kalahati lang ang natapos sa trabaho.']);

        return [$task, [['admin-resolve', $staff, (string) $dispute->id, $body], ['admin-resolve', $staff, (string) $dispute->id, $body]]];
    }, adminReset());

    expect(adminOutcomes($results))->toBe(['ok' => 2])
        ->and(W::settleGroups($context))->toBe(1)
        ->and(nonViewLogs('dispute_resolve'))->toBe(1);
    W::assertLedgerClean();
})->repeat(3);

it('takes the worker\'s late statement before a ruling or refuses it with DISPUTE_RESOLVED after', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$task, $dispute, , $worker] = raceDispute('awaiting_response');

        return [[$task, $dispute], [
            ['admin-resolve', (string) AF::staff('admin')->id, (string) $dispute->id, adminBody(['outcome' => 'refund_poster', 'note' => 'Walang sagot ang worker sa takdang oras.'])],
            ['statement', AuthFixtures::token($worker), $dispute->ulid, adminBody(['statement' => 'Natapos ko po ang lahat ng hiniling.'])],
        ]];
    }, adminReset());

    [$task, $dispute] = $context;
    expect($results[0]['ok'])->toBeTrue()
        ->and($dispute->fresh()->status->value)->toBe('resolved')
        ->and(W::settleGroups($task))->toBe(1)
        ->and(nonViewLogs())->toBe(1);

    if ($results[1]['ok']) {
        expect($dispute->fresh()->statement_worker)->toBe('Natapos ko po ang lahat ng hiniling.');
    } else {
        expect($results[1]['code'])->toBe('DISPUTE_RESOLVED')
            ->and($dispute->fresh()->statement_worker)->toBeNull();
    }

    W::assertLedgerClean();
})->repeat(3);

it('ends hidden with one cause when staff hide a task as the third report arrives', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = T::task(T::poster(0));
        foreach (range(1, 2) as $i) {
            R::reportRow(T::poster(0, 2), 'task', $task->id, $task->poster_id);
        }
        DB::table('tasks')->where('id', $task->id)->update(['report_count' => 2]);

        return [$task, [
            ['admin-hide', (string) AF::staff('moderator')->id, (string) $task->id],
            ['report', AuthFixtures::token(T::poster(0, 2)), adminBody(['type' => 'task', 'target' => $task->ulid, 'reason' => 'scam'])],
        ]];
    }, adminReset());

    expect($context->fresh()->moderation)->toBe(TaskModeration::Hidden);

    if ($results[0]['ok']) {
        expect(nonViewLogs('task_hide'))->toBe(1)
            ->and($results[1]['status'])->toBeIn([201, 422]);
    } else {
        expect($results[0]['code'])->toBe('TASK_NOT_MODERATABLE')
            ->and($results[1]['status'])->toBe(201)
            ->and(nonViewLogs())->toBe(0);
    }
})->repeat(3);

it('keeps a restored task visible when a new report arrives during the restore', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = T::task(T::poster(0));
        foreach (range(1, 3) as $i) {
            R::reportRow(T::poster(0, 2), 'task', $task->id, $task->poster_id);
        }
        DB::table('tasks')->where('id', $task->id)->update(['report_count' => 3, 'moderation' => 'hidden']);

        return [$task, [
            ['admin-restore', (string) AF::staff('admin')->id, (string) $task->id],
            ['report', AuthFixtures::token(T::poster(0, 2)), adminBody(['type' => 'task', 'target' => $task->ulid, 'reason' => 'scam'])],
        ]];
    }, adminReset());

    expect($results[0]['ok'])->toBeTrue()
        ->and($context->fresh()->moderation)->toBe(TaskModeration::Clean)
        ->and(DB::table('reports')->where('reportable_id', $context->id)->where('status', 'open')->count())->toBeLessThanOrEqual(1)
        ->and(nonViewLogs('task_restore'))->toBe(1);
})->repeat(3);

it('approves an ID once when two staff members approve it together', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $verification = Verification::factory()->for(User::factory()->tier1())->create();

        return [$verification, [
            ['admin-approve-verification', (string) AF::staff('admin')->id, (string) $verification->id],
            ['admin-approve-verification', (string) AF::staff('moderator')->id, (string) $verification->id],
        ]];
    }, adminReset());

    expect(adminOutcomes($results))->toBe(['VERIFICATION_NOT_PENDING' => 1, 'ok' => 1])
        ->and($context->fresh()->status->value)->toBe('approved')
        ->and(nonViewLogs('verify_approve'))->toBe(1)
        ->and(A::noticeCount($context->user_id, 'verification_result'))->toBe(1);
})->repeat(3);

it('leaves no pending application of a suspended worker when an apply races the suspension', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $task = A::task(T::poster(0));
        $worker = A::worker();

        return [[$task, $worker], [
            ['admin-suspend', (string) AF::staff('admin')->id, (string) $worker->id],
            ['apply', AuthFixtures::token($worker), $task->ulid, adminBody(A::applyBody())],
        ]];
    }, adminReset());

    [$task, $worker] = $context;
    expect($results[0]['ok'])->toBeTrue()
        ->and($worker->fresh()->status)->toBe(UserStatus::Suspended)
        ->and($results[1]['ok'] ? $results[1]['status'] : $results[1]['code'])->toBeIn([201, 'ACCOUNT_SUSPENDED'])
        ->and(Application::query()->where('worker_id', $worker->id)->where('status', ApplicationStatus::Pending)->count())->toBe(0)
        ->and(nonViewLogs('user_suspend'))->toBe(1);

    if ($results[1]['ok']) {
        expect(Application::query()->where('worker_id', $worker->id)->value('status'))->toBe(ApplicationStatus::Withdrawn);
    } else {
        expect(Application::query()->where('worker_id', $worker->id)->count())->toBe(0)
            ->and($task->fresh()->applicant_count)->toBe(0);
    }
})->repeat(3);

it('leaves no pending application of a suspended applicant when a reopen races the suspension', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $poster = T::poster(1000);
        $worker = A::worker();
        [$task] = A::assigned($poster, $worker, [], 1);
        $applicant = User::query()->findOrFail(Application::query()->where('task_id', $task->id)->where('status', ApplicationStatus::NotSelected)->value('worker_id'));

        return [[$task, $applicant], [
            ['admin-suspend', (string) AF::staff('admin')->id, (string) $applicant->id],
            ['withdraw-task', AuthFixtures::token($worker), $task->ulid],
        ]];
    }, adminReset());

    [$task, $applicant] = $context;
    expect($results[0]['ok'])->toBeTrue()
        ->and($results[1]['ok'] ? $results[1]['status'] : $results[1]['code'])->toBe(200)
        ->and($applicant->fresh()->status)->toBe(UserStatus::Suspended)
        ->and($task->fresh()->status)->toBe(TaskStatus::Open)
        ->and(Application::query()->where('worker_id', $applicant->id)->where('status', ApplicationStatus::Pending)->count())->toBe(0)
        ->and(nonViewLogs('user_suspend'))->toBe(1);
    A::assertInvariants($task);
})->repeat(3);

// --- 8b ------------------------------------------------------------------------------

/**
 * A pending ₱-1,500 adjustment of a user holding 3,000, requested by an admin.
 *
 * @return array{0: object, 1: User}
 */
function racePendingAdjustment(): array
{
    $user = T::poster(3000);
    $id = DB::table('adjustment_requests')->insertGetId([
        'ulid' => strtolower((string) Str::ulid()), 'user_id' => $user->id, 'amount' => -1500, 'reason' => 'Duplicate cash-in',
        'requested_by' => AF::staff('admin')->id, 'status' => 'pending', 'idempotency_key' => 'race-'.bin2hex(random_bytes(6)),
        'expires_at' => now()->addHours(72), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return [DB::table('adjustment_requests')->where('id', $id)->first(), $user];
}

function raceAdjustmentGroups(int $userId): int
{
    return DB::table('ledger_entries')->where('type', 'adjustment')->where('wallet_user_id', $userId)->distinct()->count('group_ulid');
}

it('executes an adjustment once when two staff members approve it together', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$request, $user] = racePendingAdjustment();

        return [[$request, $user], [
            ['admin-approve-adjustment', (string) AF::staff('owner')->id, (string) $request->id],
            ['admin-approve-adjustment', (string) AF::staff('admin')->id, (string) $request->id],
        ]];
    }, adminReset());

    [$request, $user] = $context;
    expect(adminOutcomes($results))->toBe(['ADJUSTMENT_NOT_PENDING' => 1, 'ok' => 1])
        ->and(DB::table('adjustment_requests')->where('id', $request->id)->value('status'))->toBe('executed')
        ->and(raceAdjustmentGroups($user->id))->toBe(1)
        ->and(WF::wallet($user)->available)->toBe(1500)
        ->and(nonViewLogs('adjustment'))->toBe(1)
        ->and(nonViewLogs())->toBe(1);
    W::assertLedgerClean();
})->repeat(3);

it('sends one half of a 600 + 600 split racing to one user for approval, never runs both (owner decision O3)', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $user = T::poster(3000);
        $requester = AF::staff('admin');
        AF::staff('owner');

        return [$user, [
            ['admin-request-adjustment', (string) $requester->id, (string) $user->id, '-600'],
            ['admin-request-adjustment', (string) $requester->id, (string) $user->id, '-600'],
        ]];
    }, adminReset());

    expect(adminOutcomes($results))->toBe(['ok' => 2])
        ->and(raceAdjustmentGroups($context->id))->toBe(1)
        ->and(DB::table('adjustment_requests')->where('status', 'pending')->count())->toBe(1)
        ->and(WF::wallet($context)->available)->toBe(2400)
        ->and(nonViewLogs('adjustment'))->toBe(1)
        ->and(nonViewLogs('adjustment_request'))->toBe(1);
    W::assertLedgerClean();
})->repeat(3);

it('lets either an approval or a rejection win, never both', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$request, $user] = racePendingAdjustment();

        return [[$request, $user], [
            ['admin-approve-adjustment', (string) AF::staff('owner')->id, (string) $request->id],
            ['admin-reject-adjustment', (string) AF::staff('admin')->id, (string) $request->id],
        ]];
    }, adminReset());

    [$request, $user] = $context;
    $status = DB::table('adjustment_requests')->where('id', $request->id)->value('status');
    expect(adminOutcomes($results))->toBe(['ADJUSTMENT_NOT_PENDING' => 1, 'ok' => 1])
        ->and($status)->toBeIn(['executed', 'rejected'])
        ->and(raceAdjustmentGroups($user->id))->toBe($status === 'executed' ? 1 : 0)
        ->and(nonViewLogs($status === 'executed' ? 'adjustment' : 'adjustment_reject'))->toBe(1)
        ->and(nonViewLogs())->toBe(1);
    W::assertLedgerClean();
})->repeat(3);

it('debits a cash-out before a freeze or refuses it after, never half of each', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $user = T::poster(500);

        return [$user, [
            ['admin-freeze-cash-out', (string) AF::staff('admin')->id, (string) $user->id],
            ['debit-cash-out', '-', (string) $user->id, '200'],
        ]];
    }, adminReset());

    expect($results[0]['ok'])->toBeTrue()
        ->and(WF::wallet($context)->cash_out_frozen)->toBeTrue()
        ->and(nonViewLogs('cash_out_freeze'))->toBe(1);

    if ($results[1]['ok']) {
        expect(WF::wallet($context)->available)->toBe(300)
            ->and(WF::wallet($context)->pending_cash_out)->toBe(200);
    } else {
        expect($results[1]['code'])->toBe('CASH_OUT_FROZEN')
            ->and(WF::wallet($context)->available)->toBe(500)
            ->and(DB::table('ledger_entries')->where('type', 'cash_out')->count())->toBe(0);
    }

    W::assertLedgerClean();
})->repeat(3);

it('holds a post racing a word change for review, or blocks it, never lets it through clean', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $word = ModerationWord::factory()->create(['word' => 'racingword', 'language' => 'fil', 'action' => 'review']);
        $poster = T::poster(1000);

        return [[$word, $poster], [
            ['admin-word-action', (string) AF::staff('moderator')->id, (string) $word->id, 'block'],
            ['post', AuthFixtures::token($poster), adminBody(T::payload(['title' => 'Bili ng racingword sa Daro'])), 'race-post-1'],
        ]];
    }, adminReset());

    [$word, $poster] = $context;
    expect($results[0]['ok'])->toBeTrue()
        ->and($word->fresh()->action->value)->toBe('block')
        ->and(nonViewLogs('moderation_word_change'))->toBe(1);

    if ($results[1]['ok']) {
        expect(DB::table('tasks')->where('poster_id', $poster->id)->value('moderation'))->toBe('held');
    } else {
        expect($results[1]['code'])->toBe('CONTENT_BLOCKED')
            ->and(DB::table('tasks')->where('poster_id', $poster->id)->count())->toBe(0);
    }
})->repeat(3);

it('keeps one active owner when two owners deactivate each other at once', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        $ana = AF::staff('owner');
        $ben = AF::staff('owner');

        return [[$ana, $ben], [
            ['admin-deactivate-staff', (string) $ana->id, (string) $ben->id],
            ['admin-deactivate-staff', (string) $ben->id, (string) $ana->id],
        ]];
    }, adminReset());

    $codes = array_map(fn (array $r) => $r['ok'] ? 'ok' : $r['code'], $results);
    expect(array_count_values($codes)['ok'] ?? 0)->toBe(1)
        ->and(array_values(array_diff($codes, ['ok'])))->each->toBeIn(['LAST_OWNER', 'FORBIDDEN'])
        ->and(AdminUser::query()->where('role', 'owner')->where('active', true)->count())->toBe(1)
        ->and(nonViewLogs('staff_deactivate'))->toBe(1);
})->repeat(3);

/*
| Plan tasks 12 and 16 (9b): the payout races. Children run with payments live
| on the fake driver and the database queue, so a released or retried payout
| is queued, never sent, inside the race; the queued ProcessCashOut jobs are
| counted. Every race ends with at most one settlement group per cash-out.
*/

/**
 * @return array<string, string>
 */
function adminPayoutEnv(): array
{
    return [
        'PAYMENTS_LIVE' => 'true',
        'PAYMENTS_DRIVER' => 'fake',
        'FAKE_GATEWAY_WEBHOOK_SECRET' => PF::SECRET,
        'PUSH_DRIVER' => 'log',
        'QUEUE_CONNECTION' => 'database',
    ];
}

function queuedPayouts(): int
{
    return DB::table('jobs')->where('payload', 'like', '%ProcessCashOut%')->count();
}

function payoutSettlements(CashOut $cashOut): int
{
    return DB::table('ledger_entries')->where('cash_out_id', $cashOut->id)->whereIn('type', ['cash_out_fee', 'cash_out_reversal'])->distinct()->count('group_ulid');
}

function raceFailedPayout(array $attributes = []): CashOut
{
    [$user, $account] = PF::tierTwoWithAccount(3000);

    return PF::cashOutIn(CashOutStatus::Failed, $user, $account, 1000, $attributes + ['failed_at' => now()->subMinutes(30), 'failure_reason' => 'account_invalid', 'attempt' => 1]);
}

it('retries a failed payout once when two staff members retry it together', function () {
    [$cashOut, $results] = TaskRace::overlapping(function () {
        $cashOut = raceFailedPayout();

        return [$cashOut, [
            ['admin-retry-payout', (string) AF::staff('admin')->id, (string) $cashOut->id],
            ['admin-retry-payout', (string) AF::staff('owner')->id, (string) $cashOut->id],
        ], [adminPayoutEnv(), adminPayoutEnv()]];
    }, adminReset());

    expect(adminOutcomes($results))->toBe(['CASH_OUT_NOT_RETRYABLE' => 1, 'ok' => 1])
        ->and($cashOut->fresh()->status)->toBe(CashOutStatus::Requested)
        ->and($cashOut->fresh()->retry_count)->toBe(1)
        ->and(queuedPayouts())->toBe(1)
        ->and(nonViewLogs('payout_retry'))->toBe(1)
        ->and(nonViewLogs())->toBe(1);
    W::assertLedgerClean();
})->repeat(3);

it('settles a failed payout once when a refund races a late payout.paid event', function () {
    [$cashOut, $results] = TaskRace::overlapping(function () {
        $cashOut = raceFailedPayout(['provider_ref' => 'rec_po_admin_race_1']);
        [$raw, $signature] = PF::fakeWebhook('payout.paid', ['ref' => 'rec_po_admin_race_1', 'amount_centavos' => $cashOut->net_amount * 100]);

        return [$cashOut, [
            ['admin-refund-payout', (string) AF::staff('admin')->id, (string) $cashOut->id],
            ['webhook', '-', base64_encode($raw), base64_encode($signature)],
        ], [adminPayoutEnv(), ['QUEUE_CONNECTION' => 'sync'] + adminPayoutEnv()]];
    }, adminReset());

    $cashOut = $cashOut->fresh();
    expect($results[1]['status'])->toBe(200)
        ->and($cashOut->status)->toBeIn([CashOutStatus::Paid, CashOutStatus::Reversed])
        ->and(payoutSettlements($cashOut))->toBe(1)
        ->and(WF::wallet($cashOut->user)->pending_cash_out)->toBe(0);

    if ($cashOut->status === CashOutStatus::Reversed) {
        expect($results[0]['ok'])->toBeTrue()
            ->and(nonViewLogs('payout_refund'))->toBe(1)
            ->and(DB::table('payment_webhooks')->where('event_ref', 'rec_po_admin_race_1')->value('error'))->toBe('paid_after_refund');
    } else {
        expect($results[0]['code'])->toBe('INVALID_TRANSITION')
            ->and(nonViewLogs('payout_refund'))->toBe(0);
    }
    W::assertLedgerClean();
})->repeat(3);

it('pays a failed payout from its late payout.paid event or retries it with the old ref cleared, never both (fix round 1, J1)', function () {
    [$cashOut, $results] = TaskRace::overlapping(function () {
        $cashOut = raceFailedPayout(['provider_ref' => 'rec_po_admin_race_j1']);
        [$raw, $signature] = PF::fakeWebhook('payout.paid', ['ref' => 'rec_po_admin_race_j1', 'amount_centavos' => $cashOut->net_amount * 100]);

        return [$cashOut, [
            ['admin-retry-payout', (string) AF::staff('admin')->id, (string) $cashOut->id],
            ['webhook', '-', base64_encode($raw), base64_encode($signature)],
        ], [adminPayoutEnv(), ['QUEUE_CONNECTION' => 'sync'] + adminPayoutEnv()]];
    }, adminReset());

    $cashOut = $cashOut->fresh();
    $event = DB::table('payment_webhooks')->where('event_ref', 'rec_po_admin_race_j1')->sole();
    expect($results[1]['status'])->toBe(200)
        ->and($cashOut->status)->toBeIn([CashOutStatus::Paid, CashOutStatus::Requested]);

    if ($cashOut->status === CashOutStatus::Paid) {
        expect($results[0]['code'])->toBe('CASH_OUT_NOT_RETRYABLE')
            ->and($cashOut->provider_ref)->toBe('rec_po_admin_race_j1')
            ->and(payoutSettlements($cashOut))->toBe(1)
            ->and(queuedPayouts())->toBe(0)
            ->and($event->error)->toBeNull()
            ->and(nonViewLogs())->toBe(0);
    } else {
        expect($results[0]['ok'])->toBeTrue()
            ->and($cashOut->provider_ref)->toBeNull()
            ->and($cashOut->retry_count)->toBe(1)
            ->and(payoutSettlements($cashOut))->toBe(0)
            ->and(WF::wallet($cashOut->user)->pending_cash_out)->toBe(1000)
            ->and(queuedPayouts())->toBe(1)
            ->and($event->processed_at)->toBeNull()
            ->and($event->error)->toBe('unknown_ref')
            ->and(nonViewLogs('payout_retry'))->toBe(1);
    }
    W::assertLedgerClean();
})->repeat(3);

it('lets either a refund or a retry of one failed payout win, never both', function () {
    [$cashOut, $results] = TaskRace::overlapping(function () {
        $cashOut = raceFailedPayout();

        return [$cashOut, [
            ['admin-refund-payout', (string) AF::staff('admin')->id, (string) $cashOut->id],
            ['admin-retry-payout', (string) AF::staff('owner')->id, (string) $cashOut->id],
        ], [adminPayoutEnv(), adminPayoutEnv()]];
    }, adminReset());

    $cashOut = $cashOut->fresh();
    expect(array_sum(array_map(fn ($r) => $r['ok'] ? 1 : 0, $results)))->toBe(1)
        ->and($cashOut->status)->toBeIn([CashOutStatus::Reversed, CashOutStatus::Requested]);

    if ($cashOut->status === CashOutStatus::Reversed) {
        expect($results[1]['code'])->toBe('CASH_OUT_NOT_RETRYABLE')
            ->and(queuedPayouts())->toBe(0)
            ->and(payoutSettlements($cashOut))->toBe(1);
    } else {
        expect($results[0]['code'])->toBe('INVALID_TRANSITION')
            ->and(queuedPayouts())->toBe(1)
            ->and(payoutSettlements($cashOut))->toBe(0);
    }
    expect(nonViewLogs())->toBe(1);
    W::assertLedgerClean();
})->repeat(3);

it('lets either clearing a fast cash-out flag or refunding its cash-out win, never both', function () {
    [$context, $results] = TaskRace::overlapping(function () {
        [$user, $account] = PF::tierTwoWithAccount(3000);
        $cashOut = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'fraud_review']);
        $flag = DB::table('fraud_flags')->insertGetId([
            'ulid' => strtolower((string) Str::ulid()), 'kind' => 'fast_cash_out', 'user_id' => $user->id, 'other_user_id' => null,
            'details' => json_encode(['cash_out_ulid' => $cashOut->ulid, 'cash_in_ulids' => [], 'hours' => 24, 'points' => 1000]),
            'status' => 'open', 'dedupe_key' => "fast_cash_out:{$cashOut->id}", 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [[$cashOut, $flag], [
            ['admin-clear-flag', (string) AF::staff('admin')->id, (string) $flag],
            ['admin-refund-payout', (string) AF::staff('owner')->id, (string) $cashOut->id],
        ], [adminPayoutEnv(), adminPayoutEnv()]];
    }, adminReset());

    [$cashOut, $flag] = $context;
    $cashOut = $cashOut->fresh();
    expect($cashOut->status)->toBeIn([CashOutStatus::Reversed, CashOutStatus::Requested]);

    if ($cashOut->status === CashOutStatus::Requested) {
        expect($results[0]['ok'])->toBeTrue()
            ->and($results[1]['code'])->toBe('INVALID_TRANSITION')
            ->and(queuedPayouts())->toBe(1)
            ->and(payoutSettlements($cashOut))->toBe(0)
            ->and(WF::wallet($cashOut->user)->pending_cash_out)->toBe(1000);
    } else {
        expect($results[1]['ok'])->toBeTrue()
            ->and(queuedPayouts())->toBe(0)
            ->and(payoutSettlements($cashOut))->toBe(1)
            ->and(WF::wallet($cashOut->user)->pending_cash_out)->toBe(0);
    }
    W::assertLedgerClean();
})->repeat(3);

it('lets either a release or a refund of a dormant hold win, and clears the mark once', function () {
    [$cashOut, $results] = TaskRace::overlapping(function () {
        [$user, $account] = PF::tierTwoWithAccount(3000);
        $user->forceFill(['dormant_review_required_at' => now()->subHour()])->save();
        $cashOut = PF::cashOutIn(CashOutStatus::Held, $user, $account, 1000, ['held_reason' => 'dormant_review']);

        return [$cashOut, [
            ['admin-release-payout', (string) AF::staff('admin')->id, (string) $cashOut->id],
            ['admin-refund-payout', (string) AF::staff('owner')->id, (string) $cashOut->id],
        ], [adminPayoutEnv(), adminPayoutEnv()]];
    }, adminReset());

    $cashOut = $cashOut->fresh();
    expect(adminOutcomes($results))->toBe(['INVALID_TRANSITION' => 1, 'ok' => 1])
        ->and($cashOut->status)->toBeIn([CashOutStatus::Requested, CashOutStatus::Reversed])
        ->and($cashOut->user->fresh()->dormant_review_required_at)->toBeNull()
        ->and(queuedPayouts())->toBe($cashOut->status === CashOutStatus::Requested ? 1 : 0)
        ->and(payoutSettlements($cashOut))->toBe($cashOut->status === CashOutStatus::Reversed ? 1 : 0)
        ->and(nonViewLogs())->toBe(1);
    W::assertLedgerClean();
})->repeat(3);
