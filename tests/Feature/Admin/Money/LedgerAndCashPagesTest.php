<?php

use App\Enums\CashOutStatus;
use App\Exceptions\Domain\CashOutFrozen;
use App\Models\CashIn;
use App\Services\WalletService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 11, Q18, D9, D12: read-only money pages (ability money.view:
| owner and admin; a moderator gets the 403 Admin/Error page).
|
| Contract assumed:
|   GET /admin/ledger      Admin/Ledger/Index, ?user={user ulid} or ?task={task ulid}
|                          (unknown ulid → 404), ?from=Y-m-d&to=Y-m-d (Manila days,
|                          inclusive) for the daily totals.
|                          props.groups: list (or cursor page) of
|                            {group_ulid, created_at, sum, legs: [{type, user_ulid, bucket, amount, balance_after}]}
|                          — every leg of each group that touches the user or the task,
|                          the platform leg included; sum = the sum of the group's legs.
|                          props.daily_totals: list of {date (Manila Y-m-d), type,
|                            credit (sum of positive amounts), debit (sum of negative amounts, ≤ 0)}
|   GET /admin/cash-ins    Admin/CashIns/Index, props.cash_ins (list), props.payments_live
|   GET /admin/cash-outs   Admin/CashOuts/Index, props.cash_outs (list), props.payments_live;
|                          ?status=failed is the failed-payouts queue, oldest first.
|   No route other than GET under admin/ledger and admin/cash-ins; under admin/cash-outs
|   only the 9b payout actions (POST retry, refund, release, reprocess-events; their
|   contracts and the per-row can_* props are in PayoutAdminTest and CashOutQueueTest).
|   The Vue pages say "Payments not live"; the cash-outs page renders "Retry payout".
|   WalletService::setCashOutFrozen(User, bool $frozen, AdminUser, string $reason):
|   locks the wallet and flips cash_out_frozen; no ledger row, no version bump (D12).
|
| A group's sum is 0 for every group moved inside the platform (escrow, settle,
| adjustment). A cash-in group is the one exception: its single leg is money
| arriving from outside (the plan's "group sums shown = 0" is read as "the shown
| sum is the true sum of the legs").
*/

beforeEach(function () {
    R::boot();
    $this->admin = AF::staff('admin');
});

/**
 * @return list<array<string, mixed>>
 */
function ledgerGroupsOn(string $query): array
{
    return AF::listOf(AF::props(AF::get(null, '/admin/ledger'.$query)), 'groups');
}

/**
 * @param  array<string, mixed>  $group
 * @return list<array{0: string, 1: string, 2: string, 3: int}>
 */
function ledgerLegsOf(array $group): array
{
    return array_map(fn (array $leg) => [$leg['type'], $leg['user_ulid'], $leg['bucket'], $leg['amount']], $group['legs']);
}

// --- ledger -------------------------------------------------------------------------

it('shows a user\'s ledger groups with every leg and the true sum of each group', function () {
    $user = T::poster(1000);
    T::lockedTask($user, 300);
    WF::service()->adjust($user, -100, AF::staff('owner'), 'Duplicate cash-in', 'ledger-page-1');
    $platform = WF::platform()->ulid;
    AF::actingAs($this->admin);

    $response = AF::get(null, "/admin/ledger?user={$user->ulid}");
    AF::assertPage($response, 'Admin/Ledger/Index');
    $groups = collect(AF::listOf(AF::props($response), 'groups'))->keyBy(fn (array $g) => $g['legs'][0]['type']);

    expect($groups->keys()->sort()->values()->all())->toBe(['adjustment', 'cash_in', 'escrow_lock'])
        ->and(ledgerLegsOf($groups['cash_in']))->toBe([['cash_in', $user->ulid, 'available', 1000]])
        ->and($groups['cash_in']['sum'])->toBe(1000)
        ->and(ledgerLegsOf($groups['escrow_lock']))->toEqualCanonicalizing([['escrow_lock', $user->ulid, 'available', -300], ['escrow_lock', $user->ulid, 'locked', 300]])
        ->and($groups['escrow_lock']['sum'])->toBe(0)
        ->and(ledgerLegsOf($groups['adjustment']))->toEqualCanonicalizing([['adjustment', $user->ulid, 'available', -100], ['adjustment', $platform, 'available', 100]])
        ->and($groups['adjustment']['sum'])->toBe(0);
});

it('shows a task\'s groups only, with the settle legs and the fee from the 5% / minimum 10 rule', function () {
    [$poster, $worker] = R::pair();
    $task = W::proofSubmitted($poster, $worker);
    WF::service()->releaseToWorker($task->fresh());
    $other = T::lockedTask(T::poster(1000), 200);
    $points = $task->points;
    $fee = max(intdiv($points * 5, 100), 10);
    AF::actingAs($this->admin);

    $groups = ledgerGroupsOn("?task={$task->ulid}");
    $settle = collect($groups)->first(fn (array $g) => collect($g['legs'])->contains('type', 'task_payout'));

    expect($groups)->toHaveCount(2)
        ->and(collect($groups)->pluck('group_ulid')->all())->not->toContain(DB::table('ledger_entries')->where('task_id', $other->id)->value('group_ulid'))
        ->and(ledgerLegsOf($settle))->toEqualCanonicalizing([
            ['escrow_release', $poster->ulid, 'locked', -$points],
            ['task_payout', $worker->ulid, 'available', $points - $fee],
            ['platform_fee', WF::platform()->ulid, 'available', $fee],
        ])
        ->and($settle['sum'])->toBe(0);

    foreach ($groups as $group) {
        expect($group['sum'])->toBe(array_sum(array_column($group['legs'], 'amount')))->toBe(0);
    }
});

it('answers 404 for a ledger filter on an unknown ulid', function () {
    AF::get($this->admin, '/admin/ledger?user='.T::poster(0)->ulid)->assertOk();

    AF::get(null, '/admin/ledger?user=01JAAAAAAAAAAAAAAAAAAAAAAA')->assertNotFound();
    AF::get(null, '/admin/ledger?task=01JAAAAAAAAAAAAAAAAAAAAAAA')->assertNotFound();
});

it('totals each type per Manila day, splitting at 00:00 Manila (16:00 UTC)', function () {
    $owner = AF::staff('owner');
    $ana = T::poster(0);
    $ben = T::poster(0);

    $this->travelTo(Carbon::parse('2026-11-09 15:59:59', 'UTC'));
    WF::fund($ana, 500);
    $this->travelTo(Carbon::parse('2026-11-09 16:00:00', 'UTC'));
    WF::fund($ben, 200);
    $this->travelTo(Carbon::parse('2026-11-10 03:30:00', 'UTC'));
    WF::service()->adjust($ben, -80, $owner, 'Duplicate cash-in', 'ledger-days-1');
    $this->travelTo(Carbon::parse('2026-11-10 16:00:00', 'UTC'));
    WF::fund($ana, 700);
    $this->travelTo(Carbon::parse('2026-11-11 01:00:00', 'UTC'));

    $totals = AF::props(AF::get($this->admin, '/admin/ledger?from=2026-11-09&to=2026-11-10'))['daily_totals'];
    $rows = collect($totals)->map(fn (array $r) => [$r['date'], $r['type'], $r['credit'], $r['debit']])->all();

    expect($rows)->toEqualCanonicalizing([
        ['2026-11-09', 'cash_in', 500, 0],
        ['2026-11-10', 'cash_in', 200, 0],
        ['2026-11-10', 'adjustment', 80, -80],
    ]);
});

it('refuses the money pages to a moderator with 403 (:dataset)', function (string $uri) {
    AF::assertForbidden(AF::get(AF::staff('moderator'), $uri));
})->with(['/admin/ledger', '/admin/cash-ins', '/admin/cash-outs', '/admin/cash-outs?status=failed']);

it('opens the money pages for owner and admin (:dataset)', function (string $role) {
    foreach (['/admin/ledger' => 'Admin/Ledger/Index', '/admin/cash-ins' => 'Admin/CashIns/Index', '/admin/cash-outs' => 'Admin/CashOuts/Index'] as $uri => $component) {
        AF::assertPage(AF::get(AF::staff($role), $uri), $component);
    }
})->with(['owner', 'admin']);

it('has GET routes only under ledger and cash-ins, and only the 9b payout actions as writes under cash-outs', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => preg_match('#^admin/(ledger|cash-ins|cash-outs)(/|$)#', $r->uri()) === 1);

    expect($routes->map(fn ($r) => $r->uri())->unique()->values()->all())->toContain('admin/ledger', 'admin/cash-ins', 'admin/cash-outs');

    foreach ($routes as $route) {
        $writes = array_values(array_diff($route->methods(), ['GET', 'HEAD']));

        if (preg_match('#^admin/cash-outs/\{[a-z_]+\}/(retry|refund|release|reprocess-events)$#', $route->uri()) === 1) {
            expect($writes)->toBe(['POST'], "{$route->uri()} accepts more than POST");

            continue;
        }

        expect($writes)->toBe([], "{$route->uri()} accepts a write method");
    }
});

it('writes nothing when a page is opened', function () {
    $user = T::poster(1000);
    $before = AF::stateWith('ledger_entries');

    foreach (["/admin/ledger?user={$user->ulid}", '/admin/cash-ins', '/admin/cash-outs', '/admin/cash-outs?status=failed'] as $uri) {
        AF::get($this->admin, $uri)->assertOk();
    }

    expect(AF::stateWith('ledger_entries'))->toBe($before)
        ->and(AF::sensitiveViews())->toBe(0);
});

// --- cash-ins and cash-outs ---------------------------------------------------------

it('lists cash-ins and says payments are not live (:dataset)', function (bool $withRows) {
    if ($withRows) {
        $paid = WF::paidCashIn(T::poster(0), 500);
        CashIn::factory()->create(['user_id' => T::poster(0)->id, 'points' => 100]);
    }

    $props = AF::props(AF::get($this->admin, '/admin/cash-ins'));

    expect($props['payments_live'])->toBeFalse()
        ->and(AF::listOf($props, 'cash_ins'))->toHaveCount($withRows ? 2 : 0);

    if ($withRows) {
        expect(collect(AF::listOf($props, 'cash_ins'))->pluck('ulid')->all())->toContain($paid->ulid);
    }
})->with(['empty' => false, 'with rows' => true]);

it('lists only failed cash-outs, oldest first, as the failed-payouts queue', function () {
    $user = T::poster(0);
    $this->travelTo(now()->subHours(30));
    $old = WF::cashOut($user, 200);
    WF::markCashOut($old, CashOutStatus::Failed);
    $this->travelBack();
    $new = WF::cashOut($user, 300);
    WF::markCashOut($new, CashOutStatus::Failed);
    $requested = WF::cashOut($user, 100);
    $paid = WF::cashOut($user, 150);
    WF::markCashOut($paid, CashOutStatus::Paid);

    $all = AF::listOf(AF::props(AF::get($this->admin, '/admin/cash-outs')), 'cash_outs');
    $failed = AF::listOf(AF::props(AF::get($this->admin, '/admin/cash-outs?status=failed')), 'cash_outs');

    expect(collect($all)->pluck('ulid')->all())->toEqualCanonicalizing([$old->ulid, $new->ulid, $requested->ulid, $paid->ulid])
        ->and(collect($failed)->pluck('ulid')->all())->toBe([$old->ulid, $new->ulid]);
});

it('says payments are not live on the failed-payouts queue', function () {
    WF::markCashOut(WF::cashOut(T::poster(0), 200), CashOutStatus::Failed);

    $props = AF::props(AF::get(AF::staff('owner'), '/admin/cash-outs?status=failed'));

    expect($props['payments_live'])->toBeFalse();
});

it('renders "Payments not live" on both cash pages and "Retry payout" on the cash-outs page', function () {
    $cashIns = (string) @file_get_contents(resource_path('js/Pages/Admin/CashIns/Index.vue'));
    $cashOuts = (string) @file_get_contents(resource_path('js/Pages/Admin/CashOuts/Index.vue'));

    expect($cashIns)->toContain('Payments not live')
        ->and($cashOuts)->toContain('Payments not live')
        ->toContain('Retry payout');
});

it('keeps the cash pages free of phone numbers and legal names', function () {
    $user = T::poster(0);
    $user->forceFill(['phone' => '+639175550188', 'legal_name' => 'Lorna Bautista Cadiz'])->save();
    WF::paidCashIn($user, 500);
    WF::markCashOut(WF::cashOut($user, 200), CashOutStatus::Failed);

    foreach (['/admin/cash-ins', '/admin/cash-outs', "/admin/ledger?user={$user->ulid}"] as $uri) {
        $response = AF::get($this->admin, $uri);
        $response->assertOk();
        expect(AF::propsJson($response))->not->toContain('+639175550188')->not->toContain('Lorna Bautista Cadiz');
    }
});

// --- WalletService::setCashOutFrozen (for task 13) -------------------------------------

it('freezes and unfreezes cash-out without a ledger row or a version bump', function () {
    $user = T::poster(500);
    $before = WF::state();

    app(WalletService::class)->setCashOutFrozen($user, true, $this->admin, 'Pair trading under review');

    expect(WF::wallet($user)->cash_out_frozen)->toBeTrue()
        ->and(WF::state())->toBe($before);

    app(WalletService::class)->setCashOutFrozen($user, false, $this->admin, 'Cleared after review');

    expect(WF::wallet($user)->cash_out_frozen)->toBeFalse()
        ->and(WF::state())->toBe($before);
});

it('makes the frozen wallet refuse a cash-out debit, and the unfrozen one accept it', function () {
    $user = T::poster(500);
    app(WalletService::class)->setCashOutFrozen($user, true, $this->admin, 'Pair trading under review');
    $cashOut = WF::cashOut($user, 200);

    expect(fn () => WF::service()->debitCashOut($cashOut))->toThrow(CashOutFrozen::class)
        ->and(WF::wallet($user)->available)->toBe(500);

    app(WalletService::class)->setCashOutFrozen($user, false, $this->admin, 'Cleared after review');
    WF::service()->debitCashOut($cashOut);

    expect(WF::wallet($user)->available)->toBe(300)
        ->and(WF::wallet($user)->pending_cash_out)->toBe(200);
    W::assertLedgerClean();
});

it('writes no admin log itself: logging belongs to the console service', function () {
    $user = T::poster(0);

    app(WalletService::class)->setCashOutFrozen($user, true, $this->admin, 'Pair trading under review');

    AF::assertNotLogged();
});

it('leaves the all-wallet daily totals off the user and task views, without computing them (fix round 1, E8)', function () {
    $user = T::poster(500);
    $task = T::lockedTask($user, 100);
    $totalsQueries = 0;
    DB::listen(function ($query) use (&$totalsQueries) {
        $totalsQueries += str_contains($query->sql, 'CONVERT_TZ') ? 1 : 0;
    });

    foreach (["/admin/ledger?user={$user->ulid}", "/admin/ledger?task={$task->ulid}"] as $uri) {
        $props = AF::props(AF::get($this->admin, $uri));
        expect($props)->toHaveKey('daily_totals')
            ->and($props['daily_totals'])->toBeNull();
    }

    expect($totalsQueries)->toBe(0)
        ->and(AF::props(AF::get($this->admin, '/admin/ledger'))['daily_totals'])->toBeArray()
        ->and($totalsQueries)->toBe(1);
});
