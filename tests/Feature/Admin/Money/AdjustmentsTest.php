<?php

use App\Models\AdminLog;
use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\ApplicationFixtures as A;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;
use Tests\Support\WorkFixtures as W;

/*
| Plan task 12, Q17, D3, D6: adjustments with a second approval.
|
| Contract assumed:
|   GET  /admin/adjustments              Admin/Adjustments/Index, props.pending and props.done
|                                        (lists of {ulid, status, amount, user: {ulid, ...}, ...});
|                                        a pending request past expires_at reads as status expired
|                                        and is no longer in pending.
|   GET  /admin/adjustments/create       Admin/Adjustments/Create, ?user={ulid} → props.user
|                                        {ulid, display_name, available}; props.idempotency_key, a
|                                        fresh key per page the form posts back.
|   POST /admin/adjustments              {user: ulid, amount: signed int ≠ 0, |amount| ≤ 1,000,000,
|                                        reason ≤ 255, idempotency_key} (body field: the console's
|                                        form, not the API's header)
|   POST /admin/adjustments/{ulid}/approve
|   POST /admin/adjustments/{ulid}/reject {reason}
|   Ability adjustments.request / adjustments.approve (owner, admin).
|
| A request runs at once when |amount| ≤ limits.adjustment_approval_over, or
| when no other eligible approver exists (active owner/admin with confirmed
| 2FA, not the requester, not linked to the target): one adjustment ledger
| group (user ±amount, platform ∓amount) whose rows carry the requester, and
| one admin log `adjustment` on the user, amount = the signed amount,
| approved_by null; over the limit its after says second_approval =
| no_eligible_approver. Otherwise an adjustment_requests row (pending,
| expires after timers.adjustment_request_hours) and one log
| `adjustment_request` (requester, on the user, signed amount); no ledger row.
| Approving runs WalletService::adjust and writes one log `adjustment` whose
| admin_user_id is the requester and approved_by the approver (the invariant
| approved_by ≠ admin_user_id); the request becomes executed with decided_by
| and decided_at. Rejecting writes `adjustment_reject` (rejecter, on the user).
| Refusals: ADMIN_SELF_ACTION (own request, linked target), 409
| ADJUSTMENT_EXPIRED, 409 ADJUSTMENT_NOT_PENDING, 409 INSUFFICIENT_POINTS,
| 409 IDEMPOTENCY_CONFLICT (same key, other request); the platform user 404.
*/

beforeEach(function () {
    R::boot();
    $this->requester = AF::staff('admin');
    $this->user = T::poster(2000);
    AF::confirmPassword();
});

const ADJ_REASON = 'Duplicate GCash cash-in on 2026-11-08, refunded by the provider';

/**
 * @param  array<string, mixed>  $overrides
 */
function adjRequest(?AdminUser $staff, User $user, int $amount, array $overrides = []): TestResponse
{
    return AF::post($staff, '/admin/adjustments', $overrides + [
        'user' => $user->ulid,
        'amount' => $amount,
        'reason' => ADJ_REASON,
        'idempotency_key' => 'adj-'.bin2hex(random_bytes(8)),
    ], '/admin/adjustments/create');
}

function adjLatest(): ?object
{
    return DB::table('adjustment_requests')->orderByDesc('id')->first();
}

function adjGroups(User $user): int
{
    return DB::table('ledger_entries')->where('type', 'adjustment')->where('wallet_user_id', $user->id)->distinct()->count('group_ulid');
}

/**
 * The legs of the user's only adjustment group as [wallet user id, amount, admin_user_id, reason].
 *
 * @return list<array{0: int, 1: int, 2: int|null, 3: string|null}>
 */
function adjLegs(User $user): array
{
    $group = DB::table('ledger_entries')->where('type', 'adjustment')->where('wallet_user_id', $user->id)->sole()->group_ulid;

    return DB::table('ledger_entries')->where('group_ulid', $group)->orderBy('id')->get()
        ->map(fn (object $r) => [(int) $r->wallet_user_id, (int) $r->amount, $r->admin_user_id === null ? null : (int) $r->admin_user_id, $r->reason])->all();
}

function adjPending(AdminUser $requester, User $user, int $amount): object
{
    AF::assertFlashSuccess(adjRequest($requester, $user, $amount));
    $request = adjLatest();
    expect($request?->status)->toBe('pending');

    return $request;
}

function adjApprove(?AdminUser $staff, object $request): TestResponse
{
    return AF::post($staff, "/admin/adjustments/{$request->ulid}/approve", [], '/admin/adjustments');
}

function adjMoneyState(): array
{
    return AF::stateWith('adjustment_requests', 'ledger_entries');
}

// --- runs at once -------------------------------------------------------------------

it('runs ₱1,000 at once even with a second admin: one group summing to zero, rows carry the requester, one log', function () {
    AF::staff('admin');
    $platform = WF::platform();
    $platformBefore = WF::wallet($platform)->available;

    AF::assertFlashSuccess(adjRequest($this->requester, $this->user, -1000));

    expect(WF::wallet($this->user)->available)->toBe(1000)
        ->and(WF::wallet($platform)->available)->toBe($platformBefore + 1000)
        ->and(adjLegs($this->user))->toBe([
            [$this->user->id, -1000, $this->requester->id, ADJ_REASON],
            [$platform->id, 1000, $this->requester->id, ADJ_REASON],
        ])
        ->and(DB::table('adjustment_requests')->where('status', 'pending')->count())->toBe(0);
    $log = AF::assertLogged($this->requester, 'adjustment', $this->user, amount: -1000);
    expect($log->reason)->toBe(ADJ_REASON)
        ->and($log->after['second_approval'] ?? null)->not->toBe('no_eligible_approver');
    W::assertLedgerClean();
});

it('credits a user out of the platform wallet on a positive adjustment', function () {
    AF::fundPlatform(5000);
    $platformBefore = WF::wallet(WF::platform())->available;

    AF::assertFlashSuccess(adjRequest($this->requester, $this->user, 250));

    expect(WF::wallet($this->user)->available)->toBe(2250)
        ->and(WF::wallet(WF::platform())->available)->toBe($platformBefore - 250);
    AF::assertLogged($this->requester, 'adjustment', $this->user, amount: 250);
    W::assertLedgerClean();
});

it('runs ₱1,001 at once when no other eligible approver exists, and the log says so (:dataset)', function (Closure $other) {
    $other($this->user);

    AF::assertFlashSuccess(adjRequest($this->requester, $this->user, -1001));

    expect(adjGroups($this->user))->toBe(1)
        ->and(WF::wallet($this->user)->available)->toBe(999)
        ->and(DB::table('adjustment_requests')->where('status', 'pending')->count())->toBe(0);
    $log = AF::assertLogged($this->requester, 'adjustment', $this->user, amount: -1001);
    expect($log->after['second_approval'] ?? null)->toBe('no_eligible_approver');
    W::assertLedgerClean();
})->with([
    'nobody else' => fn (User $u) => null,
    'only a moderator' => fn (User $u) => AF::staff('moderator'),
    'only an inactive admin' => fn (User $u) => AF::staff('admin', active: false),
    'only an admin without confirmed 2FA' => fn (User $u) => AF::staff('admin', twoFactor: false),
]);

it('refuses ₱1,001 with ADJUSTMENT_NEEDS_APPROVER when the only other approver is an owner linked to the target (owner decision O3)', function () {
    AF::staff('owner', linked: $this->user);
    $before = adjMoneyState();

    AF::assertFlashError(adjRequest($this->requester, $this->user, -1001), 'ADJUSTMENT_NEEDS_APPROVER');

    expect(adjMoneyState())->toBe($before);
});

// --- needs a second approval ---------------------------------------------------------

it('holds ₱1,001 as a pending request when another admin exists: no ledger row, one request log (:dataset)', function (int $amount) {
    AF::staff('owner');
    $before = WF::state();

    AF::assertFlashSuccess(adjRequest($this->requester, $this->user, $amount));

    $request = adjLatest();
    expect($request->status)->toBe('pending')
        ->and((int) $request->amount)->toBe($amount)
        ->and($request->reason)->toBe(ADJ_REASON)
        ->and((int) $request->requested_by)->toBe($this->requester->id)
        ->and((int) $request->user_id)->toBe($this->user->id)
        ->and($request->decided_by)->toBeNull()
        ->and(abs(strtotime($request->expires_at) - now()->addHours(72)->getTimestamp()))->toBeLessThanOrEqual(5)
        ->and(WF::state())->toBe($before);
    AF::assertLogged($this->requester, 'adjustment_request', $this->user, amount: $amount);
})->with(['debit' => -1001, 'credit' => 1001]);

it('reads the threshold from limits.adjustment_approval_over', function () {
    AF::staff('admin');
    A::setLimit('adjustment_approval_over', 500);

    AF::assertFlashSuccess(adjRequest($this->requester, $this->user, -500));
    AF::assertFlashSuccess(adjRequest($this->requester, $this->user, -501));

    expect(adjGroups($this->user))->toBe(1)
        ->and((int) DB::table('adjustment_requests')->where('status', 'pending')->value('amount'))->toBe(-501);
});

it('executes a pending request on another admin\'s approval: requester on the ledger, approver on the log', function () {
    $approver = AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);
    $platform = WF::platform();
    $ledgerBefore = DB::table('ledger_entries')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

    AF::assertFlashSuccess(adjApprove($approver, $request));

    $after = DB::table('adjustment_requests')->where('id', $request->id)->first();
    expect($after->status)->toBe('executed')
        ->and((int) $after->decided_by)->toBe($approver->id)
        ->and($after->decided_at)->not->toBeNull()
        ->and(WF::wallet($this->user)->available)->toBe(500)
        ->and(adjLegs($this->user))->toBe([
            [$this->user->id, -1500, $this->requester->id, ADJ_REASON],
            [$platform->id, 1500, $this->requester->id, ADJ_REASON],
        ])
        ->and(array_slice(DB::table('ledger_entries')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 0, count($ledgerBefore)))->toBe($ledgerBefore);

    $log = AdminLog::query()->where('action', 'adjustment')->sole();
    expect($log->admin_user_id)->toBe($this->requester->id)
        ->and($log->approved_by)->toBe($approver->id)
        ->and($log->approved_by)->not->toBe($log->admin_user_id)
        ->and($log->amount)->toBe(-1500)
        ->and($log->subject_type)->toBe('user')
        ->and($log->subject_id)->toBe($this->user->id)
        ->and(AF::writes())->toBe(2);
    W::assertLedgerClean();
});

it('refuses the requester approving their own request with ADMIN_SELF_ACTION, writing nothing', function () {
    AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);
    $before = adjMoneyState();

    AF::assertSelfRefused(adjApprove($this->requester, $request));

    expect(adjMoneyState())->toBe($before);
});

it('refuses an approver linked to the target with ADMIN_SELF_ACTION, writing nothing', function () {
    AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);
    $linked = AF::staff('admin', linked: $this->user);
    $before = adjMoneyState();

    AF::assertSelfRefused(adjApprove($linked, $request));

    expect(adjMoneyState())->toBe($before);
});

it('refuses a request on the staff member\'s own linked account', function () {
    $linked = AF::staff('owner', linked: $this->user);
    $before = adjMoneyState();

    AF::assertSelfRefused(adjRequest($linked, $this->user, -100));

    expect(adjMoneyState())->toBe($before);
});

it('refuses a moderator every adjustment page and action with 403', function () {
    AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);
    $moderator = AF::staff('moderator');
    $before = adjMoneyState();

    AF::assertForbidden(AF::get($moderator, '/admin/adjustments'));
    AF::assertForbidden(AF::get($moderator, "/admin/adjustments/create?user={$this->user->ulid}"));
    AF::assertForbidden(adjRequest($moderator, $this->user, -100));
    AF::assertForbidden(adjApprove($moderator, $request));
    AF::assertForbidden(AF::post($moderator, "/admin/adjustments/{$request->ulid}/reject", ['reason' => 'Not needed'], '/admin/adjustments'));

    expect(adjMoneyState())->toBe($before);
});

it('refuses an expired request with ADJUSTMENT_EXPIRED and shows it as expired, not pending', function () {
    $approver = AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);
    $this->travel(73)->hours();
    AF::confirmPassword();
    $before = AF::stateWith('ledger_entries');

    AF::assertFlashError(adjApprove($approver, $request), 'ADJUSTMENT_EXPIRED');

    expect(AF::stateWith('ledger_entries'))->toBe($before)
        ->and(DB::table('adjustment_requests')->where('id', $request->id)->value('status'))->toBeIn(['pending', 'expired']);

    $props = AF::props(AF::get($approver, '/admin/adjustments'));
    expect(collect(AF::listOf($props, 'pending'))->pluck('ulid')->all())->not->toContain($request->ulid)
        ->and(collect(AF::listOf($props, 'done'))->firstWhere('ulid', $request->ulid)['status'] ?? null)->toBe('expired');
});

it('still approves a request just before its 72 hours run out', function () {
    $approver = AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);
    $this->travel(71)->hours();
    AF::confirmPassword();

    AF::assertFlashSuccess(adjApprove($approver, $request));

    expect(adjGroups($this->user))->toBe(1);
});

it('reads the expiry from timers.adjustment_request_hours', function () {
    W::setSetting('timers', 'adjustment_request_hours', 2);
    $approver = AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);
    $this->travel(3)->hours();
    AF::confirmPassword();

    AF::assertFlashError(adjApprove($approver, $request), 'ADJUSTMENT_EXPIRED');
    expect(adjGroups($this->user))->toBe(0);
});

it('answers a second approval with ADJUSTMENT_NOT_PENDING and pays once', function () {
    $approver = AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);
    AF::assertFlashSuccess(adjApprove($approver, $request));
    $before = adjMoneyState();

    AF::assertFlashError(adjApprove(AF::staff('admin'), $request), 'ADJUSTMENT_NOT_PENDING');
    AF::assertFlashError(adjApprove($approver, $request), 'ADJUSTMENT_NOT_PENDING');

    expect(adjMoneyState())->toBe($before)
        ->and(adjGroups($this->user))->toBe(1);
});

it('rejects a pending request: rejected, decided_by set, no ledger row, one reject log', function () {
    $approver = AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);
    $wallets = WF::state();

    AF::assertFlashSuccess(AF::post($approver, "/admin/adjustments/{$request->ulid}/reject", ['reason' => 'The provider already refunded it'], '/admin/adjustments'));

    $after = DB::table('adjustment_requests')->where('id', $request->id)->first();
    expect($after->status)->toBe('rejected')
        ->and((int) $after->decided_by)->toBe($approver->id)
        ->and(WF::state())->toBe($wallets);
    $log = AdminLog::query()->where('action', 'adjustment_reject')->sole();
    expect($log->admin_user_id)->toBe($approver->id)
        ->and($log->subject_id)->toBe($this->user->id)
        ->and($log->amount)->toBe(-1500)
        ->and($log->reason)->toBe('The provider already refunded it');

    AF::assertFlashError(adjApprove($approver, $request), 'ADJUSTMENT_NOT_PENDING');
    expect(adjGroups($this->user))->toBe(0);
});

it('needs a reason to reject', function () {
    AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);

    AF::post(AF::staff('owner'), "/admin/adjustments/{$request->ulid}/reject", [], '/admin/adjustments')->assertSessionHasErrors('reason');

    expect(DB::table('adjustment_requests')->where('id', $request->id)->value('status'))->toBe('pending');
});

it('refuses a staff member linked to the target rejecting the request', function () {
    AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);
    $before = adjMoneyState();

    AF::assertSelfRefused(AF::post(AF::staff('owner', linked: $this->user), "/admin/adjustments/{$request->ulid}/reject", ['reason' => 'Mine'], '/admin/adjustments'));

    expect(adjMoneyState())->toBe($before);
});

// --- idempotency, balances, refusals ----------------------------------------------------

it('runs a request sent twice with the same key once (:dataset)', function (int $amount, string $what) {
    AF::staff('owner');
    $key = 'adj-double-click-1';

    AF::assertFlashSuccess(adjRequest($this->requester, $this->user, $amount, ['idempotency_key' => $key]));
    AF::assertFlashSuccess(adjRequest($this->requester, $this->user, $amount, ['idempotency_key' => $key]));

    expect(AF::writes())->toBe(1);

    if ($what === 'executed') {
        expect(adjGroups($this->user))->toBe(1)
            ->and(WF::wallet($this->user)->available)->toBe(2000 + $amount);
    } else {
        expect(DB::table('adjustment_requests')->count())->toBe(1)
            ->and(adjGroups($this->user))->toBe(0);
    }
})->with(['at once' => [-300, 'executed'], 'pending' => [-1500, 'pending']]);

it('refuses the same key for a different request with IDEMPOTENCY_CONFLICT', function () {
    AF::assertFlashSuccess(adjRequest($this->requester, $this->user, -300, ['idempotency_key' => 'adj-reused-1']));
    $before = adjMoneyState();

    AF::assertFlashError(adjRequest($this->requester, $this->user, -400, ['idempotency_key' => 'adj-reused-1']), 'IDEMPOTENCY_CONFLICT');

    expect(adjMoneyState())->toBe($before);
});

it('refuses a debit beyond the available points with INSUFFICIENT_POINTS and writes nothing', function () {
    $poor = T::poster(100);
    $before = adjMoneyState();

    AF::assertFlashError(adjRequest($this->requester, $poor, -150), 'INSUFFICIENT_POINTS');

    expect(adjMoneyState())->toBe($before);
});

it('refuses an approval the balance no longer covers, leaving the request pending', function () {
    $approver = AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);
    T::lockedTask($this->user, 1000);
    $before = adjMoneyState();

    AF::assertFlashError(adjApprove($approver, $request), 'INSUFFICIENT_POINTS');

    expect(adjMoneyState())->toBe($before)
        ->and(DB::table('adjustment_requests')->where('id', $request->id)->value('status'))->toBe('pending');
});

it('answers 404 for an adjustment of the platform wallet\'s system user', function () {
    $before = adjMoneyState();

    adjRequest($this->requester, WF::platform(), -100)->assertNotFound();

    expect(adjMoneyState())->toBe($before);
});

it('validates the amount, the reason and the key (:dataset)', function (array $body, string $field) {
    $before = adjMoneyState();

    adjRequest($this->requester, $this->user, -100, $body)->assertSessionHasErrors($field);

    expect(adjMoneyState())->toBe($before);
})->with([
    'zero' => [['amount' => 0], 'amount'],
    'over a million' => [['amount' => -1_000_001], 'amount'],
    'not a whole number' => [['amount' => -10.5], 'amount'],
    'text' => [['amount' => 'lots'], 'amount'],
    'no reason' => [['reason' => ''], 'reason'],
    'reason over 255' => [['reason' => str_repeat('r', 256)], 'reason'],
    'no key' => [['idempotency_key' => ''], 'idempotency_key'],
    'key with spaces' => [['idempotency_key' => 'two words'], 'idempotency_key'],
    'key over 89' => [['idempotency_key' => str_repeat('k', 90)], 'idempotency_key'],
]);

it('rolls back the ledger group and the log when the request fails after the log write (:dataset)', function (string $path) {
    $approver = AF::staff('owner');
    $request = $path === 'approve' ? adjPending($this->requester, $this->user, -1500) : null;
    $before = adjMoneyState();
    AF::failAfterLog();

    ($path === 'approve' ? adjApprove($approver, $request) : adjRequest($this->requester, $this->user, -300))->assertStatus(500);

    expect(adjMoneyState())->toBe($before);
})->with(['at once', 'approve']);

it('writes nothing for a staff member without 2FA or an inactive one', function () {
    AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);
    $before = adjMoneyState();

    AF::assertRedirectsToSetup(adjRequest(AF::staff('admin', twoFactor: false), $this->user, -100));
    AF::assertRedirectsToLogin(adjRequest(AF::staff('admin', active: false), $this->user, -100));
    AF::assertRedirectsToSetup(adjApprove(AF::staff('owner', twoFactor: false), $request));
    AF::assertRedirectsToLogin(adjApprove(AF::staff('owner', active: false), $request));

    expect(adjMoneyState())->toBe($before);
});

// --- pages --------------------------------------------------------------------------

it('lists pending and done requests, offering approval only to eligible staff', function () {
    $owner = AF::staff('owner');
    $request = adjPending($this->requester, $this->user, -1500);
    AF::assertFlashSuccess(adjRequest($this->requester, T::poster(500), -200));

    $forOwner = AF::props(AF::get($owner, '/admin/adjustments'));
    $forRequester = AF::props(AF::get($this->requester, '/admin/adjustments'));

    AF::assertPage(AF::get($owner, '/admin/adjustments'), 'Admin/Adjustments/Index');
    expect(collect(AF::listOf($forOwner, 'pending'))->pluck('ulid')->all())->toBe([$request->ulid])
        ->and(collect(AF::listOf($forOwner, 'pending'))->first()['amount'])->toBe(-1500)
        ->and(collect(AF::listOf($forOwner, 'pending'))->first()['can_approve'])->toBeTrue()
        ->and(collect(AF::listOf($forRequester, 'pending'))->first()['can_approve'])->toBeFalse();
});

it('opens the create form with the user\'s balance and a fresh key each time', function () {
    $first = AF::get($this->requester, "/admin/adjustments/create?user={$this->user->ulid}");
    $second = AF::get(null, "/admin/adjustments/create?user={$this->user->ulid}");

    AF::assertPage($first, 'Admin/Adjustments/Create');
    $props = AF::props($first);
    expect($props['user']['ulid'])->toBe($this->user->ulid)
        ->and($props['user']['available'])->toBe(2000)
        ->and($props['idempotency_key'])->toMatch('/\A[a-z0-9:_-]{1,89}\z/')
        ->and(AF::props($second)['idempotency_key'])->not->toBe($props['idempotency_key']);
});

it('sends the form the largest adjustment the server accepts', function () {
    expect(AF::props(AF::get($this->requester, "/admin/adjustments/create?user={$this->user->ulid}"))['max_amount'])->toBe(1_000_000);
});

it('marks a pending request as the viewer\'s own only for the staff member who asked for it', function () {
    $owner = AF::staff('owner');
    AF::assertFlashSuccess(adjRequest($this->requester, $this->user, -1500));

    expect(AF::props(AF::get($this->requester, '/admin/adjustments'))['pending'])->toHaveCount(1)->sequence(fn ($row) => $row->own_request->toBeTrue())
        ->and(AF::props(AF::get($owner, '/admin/adjustments'))['pending'])->toHaveCount(1)->sequence(fn ($row) => $row->own_request->toBeFalse());
});
