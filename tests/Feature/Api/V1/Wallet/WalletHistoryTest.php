<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\AuthFixtures;
use Tests\Support\PaymentFixtures as PF;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;

/*
| Plan task 4: GET /api/v1/wallet/history — the user's own ledger, one item per
| group with a leg on their wallet, newest first by group_ulid, 20 per page.
|
| Contract assumed (plan "Request / response shapes", Q15):
|   item = {group_ulid, kind, amount, buckets: {available, locked, pending_cash_out}, task: {ulid, title}|null,
|           cash_in: {ulid}|null, cash_out: {ulid}|null, created_at}
|   amount = net change of this wallet's available; buckets = net change per bucket of this
|   wallet only (other wallets' legs, the platform's included, never counted or shown).
|   kind by this wallet's legs in the group:
|     cash_in → cash_in; escrow_lock → task_posted; task_payout → task_paid;
|     refund (cancel, expiry, poster's part of a split) → task_refunded;
|     the poster's escrow_release with no refund leg → task_settled;
|     cash_out request → cash_out_requested; completion → cash_out_paid; reversal → cash_out_refunded;
|     adjustment → adjustment (no staff, no reason).
|   Paging follows the API's cursor convention: meta.next_cursor, sent back as ?cursor=.
| Every state is built through the real WalletService; expected amounts come from the
| fee rule (5 %, minimum 10), never from the code under test.
*/

beforeEach(fn () => PF::boot('wallet.history'));

const HISTORY_ITEM_KEYS = ['group_ulid', 'kind', 'amount', 'buckets', 'task', 'cash_in', 'cash_out', 'created_at'];

/**
 * @return list<array<string, mixed>>
 */
function historyItems(User $user, array $query = []): array
{
    return PF::history($user, $query)->assertOk()->json('data');
}

function historyItem(User $user, string $kind): array
{
    $items = array_values(array_filter(historyItems($user), fn (array $item) => $item['kind'] === $kind));
    expect($items)->toHaveCount(1, "Expected one {$kind} item");

    return $items[0];
}

it('shows a credited cash-in as cash_in with its points and ulid', function () {
    $user = PF::tierOne();
    $cashIn = WF::fund($user, 1000);

    $item = historyItem($user, 'cash_in');

    expect(array_keys($item))->toEqualCanonicalizing(HISTORY_ITEM_KEYS)
        ->and($item['amount'])->toBe(1000)
        ->and($item['buckets'])->toBe(['available' => 1000, 'locked' => 0, 'pending_cash_out' => 0])
        ->and($item['cash_in']['ulid'])->toBe($cashIn->ulid)
        ->and($item['task'])->toBeNull()
        ->and($item['cash_out'])->toBeNull()
        ->and($item['created_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$/');
});

it('shows posting a task as task_posted: available down, locked up, with the task title', function () {
    $poster = PF::tierOne(1000);
    $task = WF::task($poster, 300);
    WF::service()->lockForTask($task);

    $item = historyItem($poster, 'task_posted');

    expect($item['amount'])->toBe(-300)
        ->and($item['buckets'])->toBe(['available' => -300, 'locked' => 300, 'pending_cash_out' => 0])
        ->and($item['task'])->toBe(['ulid' => $task->ulid, 'title' => $task->title]);
});

it('shows a release as task_paid for the worker (net of the fee) and task_settled for the poster', function () {
    $poster = PF::tierOne(1000);
    $worker = PF::tierOne();
    $task = WF::task($poster, 500, $worker);
    WF::service()->lockForTask($task);
    WF::service()->releaseToWorker($task->fresh());
    $fee = max(intdiv(500 * 5, 100), 10);

    $paid = historyItem($worker, 'task_paid');
    $settled = historyItem($poster, 'task_settled');

    expect($paid['amount'])->toBe(500 - $fee)
        ->and($paid['buckets'])->toBe(['available' => 500 - $fee, 'locked' => 0, 'pending_cash_out' => 0])
        ->and($paid['task']['ulid'])->toBe($task->ulid)
        ->and($settled['amount'])->toBe(0)
        ->and($settled['buckets'])->toBe(['available' => 0, 'locked' => -500, 'pending_cash_out' => 0])
        ->and($paid['group_ulid'])->toBe($settled['group_ulid']);
});

it('shows a refund to the poster as task_refunded', function () {
    $poster = PF::tierOne(1000);
    $task = WF::task($poster, 300);
    WF::service()->lockForTask($task);
    WF::service()->refundPoster($task->fresh());

    $item = historyItem($poster, 'task_refunded');

    expect($item['amount'])->toBe(300)
        ->and($item['buckets'])->toBe(['available' => 300, 'locked' => -300, 'pending_cash_out' => 0]);
});

it('shows a dispute split as task_paid for the worker and task_refunded for the poster', function () {
    $task = WF::lockedTask(400);
    $poster = User::query()->findOrFail($task->poster_id);
    $worker = User::query()->findOrFail($task->worker_id);
    WF::service()->splitDispute(WF::dispute($task), 200);
    $fee = min(200, max(intdiv(200 * 5, 100), 10));

    expect(historyItem($worker, 'task_paid')['amount'])->toBe(200 - $fee)
        ->and(historyItem($poster, 'task_refunded')['amount'])->toBe(200)
        ->and(historyItem($poster, 'task_refunded')['buckets'])->toBe(['available' => 200, 'locked' => -400, 'pending_cash_out' => 0]);
});

it('shows a cash-out request, its payout and a reversed one with the cash-out ulid', function () {
    [$user, $account] = PF::tierTwoWithAccount(3000);
    $paid = PF::requestedCashOut($user, $account, 1000);
    WF::service()->completeCashOut($paid);
    $reversed = PF::requestedCashOut($user, $account, 500);
    WF::service()->reverseCashOut($reversed);

    $items = historyItems($user);
    $byKind = fn (string $kind) => array_values(array_filter($items, fn ($i) => $i['kind'] === $kind));

    expect($byKind('cash_out_requested'))->toHaveCount(2)
        ->and($byKind('cash_out_paid'))->toHaveCount(1)
        ->and($byKind('cash_out_refunded'))->toHaveCount(1);

    $request = collect($byKind('cash_out_requested'))->firstWhere('cash_out.ulid', $paid->ulid);
    expect($request['amount'])->toBe(-1000)
        ->and($request['buckets'])->toBe(['available' => -1000, 'locked' => 0, 'pending_cash_out' => 1000])
        ->and($byKind('cash_out_paid')[0]['amount'])->toBe(0)
        ->and($byKind('cash_out_paid')[0]['buckets'])->toBe(['available' => 0, 'locked' => 0, 'pending_cash_out' => -1000])
        ->and($byKind('cash_out_paid')[0]['cash_out']['ulid'])->toBe($paid->ulid)
        ->and($byKind('cash_out_refunded')[0]['amount'])->toBe(500)
        ->and($byKind('cash_out_refunded')[0]['buckets'])->toBe(['available' => 500, 'locked' => 0, 'pending_cash_out' => -500])
        ->and($byKind('cash_out_refunded')[0]['cash_out']['ulid'])->toBe($reversed->ulid);
});

it('shows an adjustment with its amount but no staff member and no reason (Q15)', function () {
    AF::fundPlatform(1000);
    $user = PF::tierOne();
    $staff = AF::staff('admin');
    WF::service()->adjust($user, 75, $staff, 'Goodwill credit for the Daro outage', 'history-adjust-1');

    $response = PF::history($user)->assertOk();
    $item = historyItem($user, 'adjustment');

    expect($item['amount'])->toBe(75)
        ->and((string) $response->getContent())->not->toContain('Goodwill credit')
        ->not->toContain($staff->name)
        ->not->toContain('admin_user_id');
});

it('never shows the platform\'s legs or counts them in the user\'s item', function () {
    $poster = PF::tierOne(1000);
    $worker = PF::tierOne();
    $task = WF::task($poster, 500, $worker);
    WF::service()->lockForTask($task);
    WF::service()->releaseToWorker($task->fresh());

    $content = (string) PF::history($worker)->getContent();

    expect(historyItems($worker))->toHaveCount(1)
        ->and($content)->not->toContain('platform_fee')
        ->and($content)->not->toContain(WF::platform()->ulid);
});

it('lists newest first by group', function () {
    $user = PF::tierOne();
    $first = WF::fund($user, 100);
    $second = WF::fund($user, 200);
    $third = WF::fund($user, 300);

    expect(array_column(historyItems($user), 'amount'))->toBe([300, 200, 100])
        ->and(array_column(array_column(historyItems($user), 'cash_in'), 'ulid'))->toBe([$third->ulid, $second->ulid, $first->ulid]);
});

it('never shows another user\'s groups', function () {
    $user = PF::tierOne(100);
    $other = PF::tierOne(999);
    $task = WF::task($other, 300);
    WF::service()->lockForTask($task);

    $items = historyItems($user);

    expect($items)->toHaveCount(1)
        ->and($items[0]['amount'])->toBe(100);
});

it('pages 20 groups at a time with meta.next_cursor and ends with a null cursor', function () {
    $user = PF::tierOne();
    foreach (range(1, 25) as $i) {
        WF::fund($user, $i);
    }

    $first = PF::history($user)->assertOk();
    $second = PF::history($user, ['cursor' => $first->json('meta.next_cursor')])->assertOk();

    expect($first->json('data'))->toHaveCount(20)
        ->and(array_column($first->json('data'), 'amount'))->toBe(range(25, 6))
        ->and($first->json('meta.next_cursor'))->toBeString()->not->toBe('')
        ->and(array_column($second->json('data'), 'amount'))->toBe(range(5, 1))
        ->and($second->json('meta.next_cursor'))->toBeNull();
});

it('keeps the next page stable when new groups arrive between pages', function () {
    $user = PF::tierOne();
    foreach (range(1, 25) as $i) {
        WF::fund($user, $i);
    }
    $first = PF::history($user)->assertOk();

    WF::fund($user, 777);
    $second = PF::history($user, ['cursor' => $first->json('meta.next_cursor')])->assertOk();

    expect(array_column($second->json('data'), 'amount'))->toBe(range(5, 1))
        ->and(array_intersect(array_column($first->json('data'), 'group_ulid'), array_column($second->json('data'), 'group_ulid')))->toBe([]);
});

it('refuses a cursor that was tampered with', function () {
    $user = PF::tierOne();
    foreach (range(1, 21) as $i) {
        WF::fund($user, $i);
    }

    AuthFixtures::assertValidationError(PF::history($user, ['cursor' => 'not-a-real-cursor']), 'cursor');
});

it('refuses another user\'s history cursor', function () {
    $user = PF::tierOne();
    foreach (range(1, 21) as $i) {
        WF::fund($user, $i);
    }
    $cursor = PF::history($user)->json('meta.next_cursor');

    AuthFixtures::assertValidationError(PF::history(PF::tierOne(), ['cursor' => $cursor]), 'cursor');
});

it('shows an empty history to a new user', function () {
    expect(historyItems(PF::tierOne()))->toBe([]);
});

it('lets a suspended user read their history', function () {
    $user = PF::tierOne(300);
    R::suspend($user);

    expect(historyItems($user))->toHaveCount(1);
});

it('sends no ledger internals', function () {
    [$user, $account] = PF::tierTwoWithAccount(3000);
    PF::requestedCashOut($user, $account, 1000);

    PF::assertPrivate(PF::history($user), [PF::NUMBER, (string) $user->legal_name]);
});

it('builds the page in a fixed number of queries whatever the page size', function () {
    $user = PF::tierOne();
    foreach (range(1, 3) as $i) {
        WF::fund($user, $i);
    }
    DB::enableQueryLog();
    PF::history($user)->assertOk();
    $few = count(DB::getQueryLog());

    foreach (range(1, 17) as $i) {
        WF::fund($user, $i);
    }
    DB::flushQueryLog();
    PF::history($user)->assertOk();

    expect(count(DB::getQueryLog()))->toBe($few);
});
