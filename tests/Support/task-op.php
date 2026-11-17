<?php

/*
|--------------------------------------------------------------------------
| Test-only task request runner (used by tests/Concurrency)
|--------------------------------------------------------------------------
|
| Boots the application in its own PHP process (its own database connection)
| and sends one real API request through the HTTP kernel, to prove the row
| locks of posting and cancelling under real concurrency. Refuses to run
| unless APP_ENV=testing and the database name ends in _testing.
|
| Usage:
|   php tests/Support/task-op.php post   {sanctumToken} {base64 JSON body} {Idempotency-Key}
|   php tests/Support/task-op.php cancel {sanctumToken} {taskUlid}
|   php tests/Support/task-op.php apply {sanctumToken} {taskUlid} {base64 JSON body}
|   php tests/Support/task-op.php withdraw-application {sanctumToken} {applicationUlid}
|   php tests/Support/task-op.php accept {sanctumToken} {applicationUlid}
|   php tests/Support/task-op.php shortlist {sanctumToken} {applicationUlid} {base64 JSON body}
|   php tests/Support/task-op.php message {sanctumToken} {applicationUlid} {base64 JSON body}
|   php tests/Support/task-op.php withdraw-task {sanctumToken} {taskUlid}
|   php tests/Support/task-op.php standing-penalise - {userId}
|   php tests/Support/task-op.php standing-reward - {userId}
|   php tests/Support/task-op.php start {sanctumToken} {taskUlid} {base64 JSON body}
|   php tests/Support/task-op.php proof {sanctumToken} {taskUlid} {base64 JSON body}
|   php tests/Support/task-op.php confirm {sanctumToken} {taskUlid}
|   php tests/Support/task-op.php chat-message {sanctumToken} {taskUlid} {base64 JSON body}
|   php tests/Support/task-op.php job-auto-release - - [{now}]
|   php tests/Support/task-op.php job-expire - - [{now}]
|   php tests/Support/task-op.php job-pick-reminders - - [{now}]
|   php tests/Support/task-op.php job-auto-release-warnings - - [{now}]
|   php tests/Support/task-op.php dispute {sanctumToken} {taskUlid} {base64 JSON body}
|   php tests/Support/task-op.php statement {sanctumToken} {disputeUlid} {base64 JSON body}
|   php tests/Support/task-op.php rate {sanctumToken} {taskUlid} {base64 JSON body}
|   php tests/Support/task-op.php report {sanctumToken} {base64 JSON body}
|   php tests/Support/task-op.php cancel-request {sanctumToken} {taskUlid}
|   php tests/Support/task-op.php cancel-accept {sanctumToken} {taskUlid}
|   php tests/Support/task-op.php job-reveal-ratings - - [{now}]
|   php tests/Support/task-op.php admin-resolve {adminUserId} {disputeId} {base64 JSON {outcome, worker_share, note}}
|   php tests/Support/task-op.php admin-hide {adminUserId} {taskId}
|   php tests/Support/task-op.php admin-restore {adminUserId} {taskId}
|   php tests/Support/task-op.php admin-approve-verification {adminUserId} {verificationId}
|   php tests/Support/task-op.php admin-suspend {adminUserId} {userId}
|   php tests/Support/task-op.php admin-approve-adjustment {adminUserId} {adjustmentRequestId}
|   php tests/Support/task-op.php admin-reject-adjustment {adminUserId} {adjustmentRequestId}
|   php tests/Support/task-op.php admin-request-adjustment {adminUserId} {userId} {signed amount}
|   php tests/Support/task-op.php admin-freeze-cash-out {adminUserId} {userId}
|   php tests/Support/task-op.php admin-word-action {adminUserId} {moderationWordId} {block|review}
|   php tests/Support/task-op.php admin-deactivate-staff {adminUserId} {targetAdminUserId}
|   php tests/Support/task-op.php debit-cash-out - {userId} {points}
|   php tests/Support/task-op.php webhook - {base64 raw body} {base64 Fake-Signature}
|   php tests/Support/task-op.php cash-out {sanctumToken} {base64 JSON body} {Idempotency-Key}
|   php tests/Support/task-op.php make-default {sanctumToken} {payoutAccountUlid}
|   php tests/Support/task-op.php process-cash-out - {cashOutId}
|   php tests/Support/task-op.php job-expire-cash-ins - - [{now}]
|   php tests/Support/task-op.php job-refund-failed-payouts - - [{now}]
|   php tests/Support/task-op.php admin-retry-payout {adminUserId} {cashOutId}
|   php tests/Support/task-op.php admin-refund-payout {adminUserId} {cashOutId}
|   php tests/Support/task-op.php admin-release-payout {adminUserId} {cashOutId}
|   php tests/Support/task-op.php admin-clear-flag {adminUserId} {fraudFlagId}
|
| 8b admin ops assume these service methods (plan tasks 12, 13, 15, 16):
|   AdjustmentService::approve(AdminUser, AdjustmentRequest)
|   AdjustmentService::reject(AdminUser, AdjustmentRequest, string $reason)
|   FraudService::freezeCashOut(AdminUser, User, string $reason)
|   ReferenceDataService::changeWord(AdminUser, ModerationWord, ModerationAction, string $reason)
|   StaffService::deactivate(AdminUser $owner, AdminUser $staff, string $reason)
| 9b admin ops assume (plan tasks 12, 13):
|   PayoutAdminService::retry|refund|release(AdminUser, CashOut, string $reason)
|   FraudService::clear(AdminUser, FraudFlag, string $reason)
| debit-cash-out creates a requested cash-out and calls WalletService::debitCashOut
| in one transaction, so a refused debit leaves no row (as CashOutService::request).
|
| Phase 9 ops: webhook posts a signed fake provider event to
| /api/v1/webhooks/fake; cash-out and make-default are the wallet endpoints;
| process-cash-out runs ProcessCashOut::handle() for the cash-out. With
| PAYMENT_OP_RECORDING=1 the child swaps tests/Support/RecordingGateway in
| for the fake (every payout accepted) and reports how many payouts it sent
| as "value". job-expire-cash-ins takes no row lock: its first locking
| statement is the conditional UPDATE of cash_ins.
|
| The admin ops call the Phase 8 console services directly as that staff
| member, with no request (the console is a session app; its row locks are
| in the services). A domain refusal prints its code and status like a
| request would; an authorization refusal prints FORBIDDEN / 403.
|
| accept also takes an optional {now} as its fourth argument. {now} (any
| date Carbon parses) freezes the clock of that process only, so two racers
| can stand on either side of a deadline. TASK_OP_NOW in the environment
| freezes the clock of any op the same way (TaskRace::race takes one
| environment per racer).
|
| The job ops run the job's handle() with no request. The reminder and warning
| jobs take no row lock: their first locking statement is the atomic UPDATE of
| a reminder stamp on tasks, which is what the racing processes queue on.
|
| The standing ops call StandingService inside one transaction, with no request:
| their first locking statement is the UPDATE of user_stats, which is the row
| lock the racing processes must queue on.
|
| Barrier: once booted, the process prints READY and waits for a line (GO) on
| STDIN, so the parent releases every racer at the same moment.
|
| TASK_OP_HOLD_MS (test-only) keeps the first row lock of the request that many
| milliseconds after its SELECT ... FOR UPDATE returns, so racing processes
| have to wait. first_lock_started_at is when that query was sent, locked_at
| when it returned with the lock.
|
| Prints one JSON line and exits 0:
|   {"ok":true,"status":201,"code":null,"ulid":"01J...","go_at":...,"first_lock_started_at":...,"locked_at":...}
|   {"ok":false,"status":409,"code":"INSUFFICIENT_POINTS","ulid":null,...}
| Any other error prints {"ok":false,"code":"ERROR","message":"..."} and exits 2.
*/

use App\Enums\DisputeOutcome;
use App\Enums\ModerationAction;
use App\Enums\StandingReason;
use App\Exceptions\Domain\DomainException;
use App\Jobs\AutoReleaseTasks;
use App\Jobs\ExpireCashIns;
use App\Jobs\ExpireTasks;
use App\Jobs\ProcessCashOut;
use App\Jobs\RefundFailedPayouts;
use App\Jobs\RevealRatings;
use App\Jobs\SendAutoReleaseWarnings;
use App\Jobs\SendPickReminders;
use App\Models\AdjustmentRequest;
use App\Models\AdminUser;
use App\Models\CashOut;
use App\Models\Dispute;
use App\Models\FraudFlag;
use App\Models\ModerationWord;
use App\Models\Task;
use App\Models\User;
use App\Models\Verification;
use App\Services\Admin\AdjustmentService;
use App\Services\Admin\FraudService;
use App\Services\Admin\ModerationService;
use App\Services\Admin\PayoutAdminService;
use App\Services\Admin\ReferenceDataService;
use App\Services\Admin\StaffService;
use App\Services\Admin\UserAdminService;
use App\Services\DisputeService;
use App\Services\StandingService;
use App\Services\VerificationService;
use App\Services\WalletService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\RecordingGateway;
use Tests\Support\WalletFixtures;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

$database = (string) config('database.connections.'.config('database.default').'.database');

if (! $app->environment('testing') || ! str_ends_with($database, '_testing')) {
    fwrite(STDERR, "Refusing to run outside the testing environment/database [{$database}].\n");
    exit(3);
}

[, $op, $token, $arg, $key] = array_pad($argv, 5, null);
$holdMs = (int) getenv('TASK_OP_HOLD_MS');
$firstLockStartedAt = null;
$lockedAt = null;
$goAt = null;

$isLock = static fn (string $sql): bool => str_contains(strtolower($sql), 'for update')
    || (str_starts_with($op ?? '', 'standing-') && preg_match('/^\s*update\s+`?user_stats`?\s/i', $sql) === 1)
    || (in_array($op, ['job-pick-reminders', 'job-auto-release-warnings'], true) && preg_match('/^\s*update\s+`?tasks`?\s.*(reminded_at|warned_at)/is', $sql) === 1)
    || ($op === 'job-expire-cash-ins' && preg_match('/^\s*update\s+`?cash_ins`?\s/i', $sql) === 1);

$jobs = [
    'job-auto-release' => AutoReleaseTasks::class,
    'job-expire' => ExpireTasks::class,
    'job-pick-reminders' => SendPickReminders::class,
    'job-auto-release-warnings' => SendAutoReleaseWarnings::class,
    'job-reveal-ratings' => RevealRatings::class,
    'job-expire-cash-ins' => ExpireCashIns::class,
    'job-refund-failed-payouts' => RefundFailedPayouts::class,
];

$recording = $op === 'process-cash-out' && getenv('PAYMENT_OP_RECORDING') === '1' ? RecordingGateway::install() : null;

if (($op === 'accept' || isset($jobs[$op])) && $key !== null && $key !== '') {
    Carbon::setTestNow(Carbon::parse($key));
} elseif (($now = getenv('TASK_OP_NOW')) !== false && $now !== '') {
    Carbon::setTestNow(Carbon::parse($now));
}

DB::beforeExecuting(function (string $sql) use (&$firstLockStartedAt, $isLock) {
    if ($firstLockStartedAt === null && $isLock($sql)) {
        $firstLockStartedAt = microtime(true);
    }
});

DB::listen(function (QueryExecuted $query) use ($holdMs, &$lockedAt, $isLock) {
    if ($lockedAt === null && $isLock($query->sql)) {
        $lockedAt = microtime(true);
        usleep($holdMs * 1000);
    }
});

try {
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer {$token}", 'REMOTE_ADDR' => '127.0.0.1'];

    $request = match ($op) {
        'post' => Request::create('/api/v1/tasks', 'POST', [], [], [], $server + ['HTTP_IDEMPOTENCY_KEY' => (string) $key], (string) base64_decode((string) $arg)),
        'cancel' => Request::create("/api/v1/tasks/{$arg}/cancel", 'POST', [], [], [], $server),
        'apply' => Request::create("/api/v1/tasks/{$arg}/applications", 'POST', [], [], [], $server, (string) base64_decode((string) $key)),
        'withdraw-application' => Request::create("/api/v1/applications/{$arg}", 'DELETE', [], [], [], $server),
        'accept' => Request::create("/api/v1/applications/{$arg}/accept", 'POST', [], [], [], $server),
        'shortlist' => Request::create("/api/v1/applications/{$arg}/shortlist", 'POST', [], [], [], $server, (string) base64_decode((string) $key)),
        'message' => Request::create("/api/v1/applications/{$arg}/messages", 'POST', [], [], [], $server, (string) base64_decode((string) $key)),
        'withdraw-task' => Request::create("/api/v1/tasks/{$arg}/withdraw", 'POST', [], [], [], $server),
        'start' => Request::create("/api/v1/tasks/{$arg}/start", 'POST', [], [], [], $server, (string) base64_decode((string) $key)),
        'proof' => Request::create("/api/v1/tasks/{$arg}/proof", 'POST', [], [], [], $server, (string) base64_decode((string) $key)),
        'confirm' => Request::create("/api/v1/tasks/{$arg}/confirm", 'POST', [], [], [], $server),
        'chat-message' => Request::create("/api/v1/tasks/{$arg}/messages", 'POST', [], [], [], $server, (string) base64_decode((string) $key)),
        'dispute' => Request::create("/api/v1/tasks/{$arg}/dispute", 'POST', [], [], [], $server, (string) base64_decode((string) $key)),
        'statement' => Request::create("/api/v1/disputes/{$arg}/statement", 'POST', [], [], [], $server, (string) base64_decode((string) $key)),
        'rate' => Request::create("/api/v1/tasks/{$arg}/rating", 'POST', [], [], [], $server, (string) base64_decode((string) $key)),
        'report' => Request::create('/api/v1/reports', 'POST', [], [], [], $server, (string) base64_decode((string) $arg)),
        'cancel-request' => Request::create("/api/v1/tasks/{$arg}/cancel-request", 'POST', [], [], [], $server),
        'cancel-accept' => Request::create("/api/v1/tasks/{$arg}/cancel-request/accept", 'POST', [], [], [], $server),
        'webhook' => Request::create('/api/v1/webhooks/fake', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_FAKE_SIGNATURE' => (string) base64_decode((string) $key)], (string) base64_decode((string) $arg)),
        'cash-out' => Request::create('/api/v1/wallet/cash-outs', 'POST', [], [], [], $server + ['HTTP_IDEMPOTENCY_KEY' => (string) $key], (string) base64_decode((string) $arg)),
        'make-default' => Request::create("/api/v1/wallet/payout-accounts/{$arg}", 'PATCH', [], [], [], $server, '{"is_default":true}'),
        'admin-resolve', 'admin-hide', 'admin-restore', 'admin-approve-verification', 'admin-suspend',
        'admin-approve-adjustment', 'admin-reject-adjustment', 'admin-request-adjustment', 'admin-freeze-cash-out', 'admin-word-action', 'admin-deactivate-staff', 'debit-cash-out',
        'admin-retry-payout', 'admin-refund-payout', 'admin-release-payout', 'admin-clear-flag',
        'standing-penalise', 'standing-reward', 'job-auto-release', 'job-expire', 'job-pick-reminders', 'job-auto-release-warnings', 'job-reveal-ratings',
        'process-cash-out', 'job-expire-cash-ins', 'job-refund-failed-payouts' => null,
        default => throw new InvalidArgumentException("Unknown op [{$op}]."),
    };

    echo 'READY', PHP_EOL;
    fgets(STDIN);
    $goAt = microtime(true);

    $value = null;

    if ($request === null && isset($jobs[$op])) {
        $app->call([new $jobs[$op], 'handle']);
        $body = [];
        $status = 200;
    } elseif ($request === null && str_starts_with((string) $op, 'admin-')) {
        $staff = AdminUser::query()->findOrFail((int) $token);
        $body = [];
        $status = 200;

        try {
            match ($op) {
                'admin-resolve' => (function () use ($app, $staff, $arg, $key): void {
                    $input = json_decode((string) base64_decode((string) $key), true);
                    $app->make(DisputeService::class)->resolve(
                        $staff, Dispute::query()->findOrFail((int) $arg), DisputeOutcome::from($input['outcome']), $input['worker_share'] ?? null, $input['note'],
                    );
                })(),
                'admin-hide' => $app->make(ModerationService::class)->hideTask($staff, Task::query()->findOrFail((int) $arg), 'Race test hide'),
                'admin-restore' => $app->make(ModerationService::class)->restoreTask($staff, Task::query()->findOrFail((int) $arg), 'Race test restore'),
                'admin-approve-verification' => $app->make(VerificationService::class)->approve(Verification::query()->findOrFail((int) $arg), $staff, 'Rosa Maria Dumaguete', '1994-03-15'),
                'admin-suspend' => $app->make(UserAdminService::class)->suspend($staff, User::query()->findOrFail((int) $arg), 'Race test suspend'),
                'admin-approve-adjustment' => $app->make(AdjustmentService::class)->approve($staff, AdjustmentRequest::query()->findOrFail((int) $arg)),
                'admin-reject-adjustment' => $app->make(AdjustmentService::class)->reject($staff, AdjustmentRequest::query()->findOrFail((int) $arg), 'Race test reject'),
                'admin-request-adjustment' => $app->make(AdjustmentService::class)->request($staff, User::query()->findOrFail((int) $arg), (int) $key, 'Race test split', 'race-'.bin2hex(random_bytes(8))),
                'admin-freeze-cash-out' => $app->make(FraudService::class)->freezeCashOut($staff, User::query()->findOrFail((int) $arg), 'Race test freeze'),
                'admin-word-action' => $app->make(ReferenceDataService::class)->changeWord($staff, ModerationWord::query()->findOrFail((int) $arg), ModerationAction::from((string) $key), 'Race test word'),
                'admin-deactivate-staff' => $app->make(StaffService::class)->deactivate($staff, AdminUser::query()->findOrFail((int) $arg), 'Race test deactivate'),
                'admin-retry-payout' => $app->make(PayoutAdminService::class)->retry($staff, CashOut::query()->findOrFail((int) $arg), 'Race test retry'),
                'admin-refund-payout' => $app->make(PayoutAdminService::class)->refund($staff, CashOut::query()->findOrFail((int) $arg), 'Race test refund'),
                'admin-release-payout' => $app->make(PayoutAdminService::class)->release($staff, CashOut::query()->findOrFail((int) $arg), 'Race test release'),
                'admin-clear-flag' => $app->make(FraudService::class)->clear($staff, FraudFlag::query()->findOrFail((int) $arg), 'Race test clear'),
            };
        } catch (DomainException $e) {
            [$status, $body] = [$e->status(), ['code' => $e->errorCode()]];
        } catch (AuthorizationException) {
            [$status, $body] = [403, ['code' => 'FORBIDDEN']];
        }
    } elseif ($op === 'process-cash-out') {
        $body = [];
        $status = 200;

        try {
            $app->call([new ProcessCashOut(CashOut::query()->findOrFail((int) $arg)), 'handle']);
        } catch (DomainException $e) {
            [$status, $body] = [$e->status(), ['code' => $e->errorCode()]];
        }

        $value = $recording === null ? null : count($recording->payouts);
    } elseif ($op === 'debit-cash-out') {
        $body = [];
        $status = 200;

        try {
            // The users row first, as CashOutService::request takes it (0009 lock order).
            DB::transaction(fn () => $app->make(WalletService::class)->debitCashOut(WalletFixtures::cashOut(User::query()->whereKey((int) $arg)->lockForUpdate()->firstOrFail(), (int) $key)));
        } catch (DomainException $e) {
            [$status, $body] = [$e->status(), ['code' => $e->errorCode()]];
        }
    } elseif ($request === null) {
        $standing = $app->make(StandingService::class);
        $value = DB::transaction(fn () => $op === 'standing-penalise'
            ? $standing->penalise((int) $arg, StandingReason::WorkerDropout)
            : $standing->reward((int) $arg));
        $body = [];
        $status = 200;
    } else {
        $response = $app->make(HttpKernel::class)->handle($request);
        $body = json_decode((string) $response->getContent(), true) ?: [];
        $status = $response->getStatusCode();
    }

    echo json_encode([
        'ok' => $status < 300,
        'status' => $status,
        'code' => $body['code'] ?? null,
        'ulid' => $body['data']['ulid'] ?? null,
        'value' => $value,
        'go_at' => $goAt,
        'first_lock_started_at' => $firstLockStartedAt,
        'locked_at' => $lockedAt,
    ]), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => 'ERROR', 'message' => get_class($e).': '.$e->getMessage()]), PHP_EOL;
    exit(2);
}
