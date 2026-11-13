<?php

use App\Exceptions\Domain\CashOutFrozen;
use App\Models\AdminUser;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;

/*
| Plan task 13, Q19: the fraud flags queue and its actions (ability
| fraud.manage: owner and admin; a moderator gets the 403 Admin/Error page).
|
| Contract assumed:
|   GET  /admin/fraud-flags                 Admin/FraudFlags/Index, props.flags: the open flags,
|                                           oldest first, each {ulid, kind, status, users: [{ulid,
|                                           display_name}, …] (both users), tasks: [{ulid, …}]}
|   POST /admin/fraud-flags/{ulid}/clear    {reason} → status cleared, reviewed_by, reviewed_at;
|                                           one log fraud_clear on the flag (morph alias fraud_flag),
|                                           before {status: open}, after {status: cleared};
|                                           a flag no longer open → 409 FRAUD_FLAG_NOT_OPEN
|   POST /admin/users/{ulid}/cash-out-freeze    {reason} → wallets.cash_out_frozen true through
|   POST /admin/users/{ulid}/cash-out-unfreeze  WalletService::setCashOutFrozen; one log
|                                           cash_out_freeze / cash_out_unfreeze on the user, before/after
|                                           {cash_out_frozen}; no ledger row, no wallet version bump;
|                                           freezing a frozen wallet (or unfreezing an unfrozen one)
|                                           → 409 INVALID_TRANSITION; the platform user → 404
|   Self-action: a flag naming the linked account, a freeze of it → 403 ADMIN_SELF_ACTION.
|   The dashboard's queues.fraud_flags {count, overdue (open over 48 h), url /admin/fraud-flags}
|   goes to owner and admin only.
*/

beforeEach(function () {
    R::boot();
    AF::confirmPassword();
    $this->admin = AF::staff('admin');
    $this->ana = T::poster(500);
    $this->ben = T::poster(500);
    $this->ana->forceFill(['display_name' => 'Ana Fraudcheck'])->save();
    $this->tasks = [T::task($this->ana, ['status' => 'completed', 'worker_id' => $this->ben->id, 'completed_at' => now()->subDay()])];
    $this->flag = fraudFlagRow($this->ana, $this->ben, $this->tasks);
});

/**
 * An open pair-trading flag inserted directly, as the job would leave it.
 *
 * @param  list<Task>  $tasks
 */
function fraudFlagRow(User $a, User $b, array $tasks = [], ?string $createdAt = null, string $status = 'open'): object
{
    $id = DB::table('fraud_flags')->insertGetId([
        'ulid' => strtolower((string) Str::ulid()),
        'kind' => 'pair_trading',
        'user_id' => $a->id,
        'other_user_id' => $b->id,
        'details' => json_encode(['task_ulids' => array_map(fn ($t) => $t->ulid, $tasks), 'count' => count($tasks)]),
        'status' => $status,
        'dedupe_key' => "pair_trading:{$a->id}:{$b->id}",
        'created_at' => $createdAt ?? now(),
        'updated_at' => $createdAt ?? now(),
    ]);

    return DB::table('fraud_flags')->where('id', $id)->first();
}

function fraudClear(?AdminUser $staff, object $flag, array $body = ['reason' => 'Neighbours who really help each other']): TestResponse
{
    return AF::post($staff, "/admin/fraud-flags/{$flag->ulid}/clear", $body, '/admin/fraud-flags');
}

function fraudFreeze(?AdminUser $staff, User $user, string $action = 'cash-out-freeze', array $body = ['reason' => 'Pair trading under review']): TestResponse
{
    return AF::post($staff, "/admin/users/{$user->ulid}/{$action}", $body, '/admin/fraud-flags');
}

function fraudState(): array
{
    return AF::stateWith('fraud_flags', 'ledger_entries') + ['frozen' => DB::table('wallets')->orderBy('user_id')->pluck('cash_out_frozen', 'user_id')->all()];
}

// --- page ---------------------------------------------------------------------------

it('lists the open flags oldest first with both users and the tasks', function () {
    $cara = T::poster(0);
    $older = fraudFlagRow($cara, $this->ben, [], now()->subDays(3)->toDateTimeString());
    fraudFlagRow($cara, $this->ana, [], null, 'cleared');

    $response = AF::get($this->admin, '/admin/fraud-flags');

    AF::assertPage($response, 'Admin/FraudFlags/Index');
    $flags = AF::listOf(AF::props($response), 'flags');
    expect(array_column($flags, 'ulid'))->toBe([$older->ulid, $this->flag->ulid])
        ->and($flags[1]['kind'])->toBe('pair_trading')
        ->and(array_column($flags[1]['users'], 'ulid'))->toEqualCanonicalizing([$this->ana->ulid, $this->ben->ulid])
        ->and(array_column($flags[1]['tasks'], 'ulid'))->toBe([$this->tasks[0]->ulid]);
});

it('keeps phone numbers and legal names off the fraud page', function () {
    $this->ana->forceFill(['phone' => '+639175550177', 'legal_name' => 'Ana Liza Torres'])->save();

    $response = AF::get($this->admin, '/admin/fraud-flags');

    $response->assertOk();
    expect(AF::propsJson($response))->not->toContain('+639175550177')->not->toContain('Ana Liza Torres');
});

it('refuses a moderator the page and every action with 403, writing nothing', function () {
    $moderator = AF::staff('moderator');
    $before = fraudState();

    AF::assertForbidden(AF::get($moderator, '/admin/fraud-flags'));
    AF::assertForbidden(fraudClear($moderator, $this->flag));
    AF::assertForbidden(fraudFreeze($moderator, $this->ana));
    AF::assertForbidden(fraudFreeze($moderator, $this->ana, 'cash-out-unfreeze'));

    expect(fraudState())->toBe($before);
});

// --- clear --------------------------------------------------------------------------

it('clears a flag: cleared, reviewed by and at, one fraud_clear log (:dataset)', function (string $role) {
    $staff = AF::staff($role);

    AF::assertFlashSuccess(fraudClear($staff, $this->flag));

    $after = DB::table('fraud_flags')->where('id', $this->flag->id)->first();
    expect($after->status)->toBe('cleared')
        ->and((int) $after->reviewed_by)->toBe($staff->id)
        ->and($after->reviewed_at)->not->toBeNull();
    $log = AF::logs('fraud_clear')->sole();
    expect($log->admin_user_id)->toBe($staff->id)
        ->and($log->subject_type)->toBe('fraud_flag')
        ->and($log->subject_id)->toBe($this->flag->id)
        ->and($log->before)->toMatchArray(['status' => 'open'])
        ->and($log->after)->toMatchArray(['status' => 'cleared'])
        ->and($log->reason)->toBe('Neighbours who really help each other')
        ->and(AF::writes())->toBe(1)
        ->and(collect(AF::listOf(AF::props(AF::get($staff, '/admin/fraud-flags')), 'flags'))->pluck('ulid')->all())->not->toContain($this->flag->ulid);
})->with(['owner', 'admin']);

it('refuses to clear a flag that is no longer open', function () {
    AF::assertFlashSuccess(fraudClear($this->admin, $this->flag));
    $before = fraudState();

    AF::assertFlashError(fraudClear(AF::staff('owner'), $this->flag), 'FRAUD_FLAG_NOT_OPEN');

    expect(fraudState())->toBe($before);
});

it('refuses staff linked to either user of the flag (:dataset)', function (string $who) {
    $before = fraudState();

    AF::assertSelfRefused(fraudClear(AF::staff('owner', linked: $this->{$who}), $this->flag));

    expect(fraudState())->toBe($before);
})->with(['ana', 'ben']);

it('needs a reason to clear', function () {
    fraudClear($this->admin, $this->flag, [])->assertSessionHasErrors('reason');

    expect(DB::table('fraud_flags')->where('id', $this->flag->id)->value('status'))->toBe('open');
});

// --- freeze and unfreeze -------------------------------------------------------------

it('freezes cash-out with one log, no ledger row and no wallet version bump', function () {
    $wallets = WF::state();

    AF::assertFlashSuccess(fraudFreeze($this->admin, $this->ana));

    expect(WF::wallet($this->ana)->cash_out_frozen)->toBeTrue()
        ->and(WF::state())->toBe($wallets);
    AF::assertLogged($this->admin, 'cash_out_freeze', $this->ana, ['cash_out_frozen' => false], ['cash_out_frozen' => true]);
});

it('unfreezes cash-out with one cash_out_unfreeze log', function () {
    WF::freezeCashOut($this->ana);

    AF::assertFlashSuccess(fraudFreeze($this->admin, $this->ana, 'cash-out-unfreeze', ['reason' => 'Cleared after a call']));

    expect(WF::wallet($this->ana)->cash_out_frozen)->toBeFalse();
    AF::assertLogged($this->admin, 'cash_out_unfreeze', $this->ana, ['cash_out_frozen' => true], ['cash_out_frozen' => false]);
});

it('refuses to freeze a frozen wallet or unfreeze an unfrozen one with INVALID_TRANSITION', function () {
    $before = fraudState();
    AF::assertFlashError(fraudFreeze($this->admin, $this->ana, 'cash-out-unfreeze'), 'INVALID_TRANSITION');
    expect(fraudState())->toBe($before);

    WF::freezeCashOut($this->ana);
    $before = fraudState();
    AF::assertFlashError(fraudFreeze($this->admin, $this->ana), 'INVALID_TRANSITION');
    expect(fraudState())->toBe($before);
});

it('makes the frozen wallet refuse a cash-out, as WalletService already does', function () {
    AF::assertFlashSuccess(fraudFreeze($this->admin, $this->ana));
    $cashOut = WF::cashOut($this->ana, 200);

    expect(fn () => WF::service()->debitCashOut($cashOut))->toThrow(CashOutFrozen::class)
        ->and(WF::wallet($this->ana)->available)->toBe(500);
});

it('refuses to freeze the staff member\'s own linked account', function () {
    $before = fraudState();

    AF::assertSelfRefused(fraudFreeze(AF::staff('owner', linked: $this->ana), $this->ana));

    expect(fraudState())->toBe($before);
});

it('answers 404 for the platform wallet\'s system user', function () {
    $before = fraudState();

    fraudFreeze($this->admin, WF::platform())->assertNotFound();

    expect(fraudState())->toBe($before);
});

it('needs a reason to freeze', function () {
    fraudFreeze($this->admin, $this->ana, 'cash-out-freeze', [])->assertSessionHasErrors('reason');

    expect(WF::wallet($this->ana)->cash_out_frozen)->toBeFalse();
});

it('rolls back the change and the log when the request fails after the log write (:dataset)', function (string $action) {
    $before = fraudState();
    AF::failAfterLog();

    ($action === 'clear' ? fraudClear($this->admin, $this->flag) : fraudFreeze($this->admin, $this->ana))->assertStatus(500);

    expect(fraudState())->toBe($before);
})->with(['clear', 'freeze']);

it('writes nothing for a staff member without 2FA or an inactive one', function () {
    $before = fraudState();

    AF::assertRedirectsToSetup(fraudClear(AF::staff('admin', twoFactor: false), $this->flag));
    AF::assertRedirectsToLogin(fraudClear(AF::staff('admin', active: false), $this->flag));
    AF::assertRedirectsToSetup(fraudFreeze(AF::staff('owner', twoFactor: false), $this->ana));
    AF::assertRedirectsToLogin(fraudFreeze(AF::staff('owner', active: false), $this->ana));

    expect(fraudState())->toBe($before);
});

// --- dashboard ------------------------------------------------------------------------

it('counts open flags on the dashboard for owner and admin, with those open over 48 hours overdue', function (string $role) {
    fraudFlagRow(T::poster(0), $this->ben, [], now()->subHours(49)->toDateTimeString());
    fraudFlagRow(T::poster(0), $this->ben, [], now()->subHours(50)->toDateTimeString(), 'cleared');

    $queue = AF::props(AF::get(AF::staff($role), '/admin'))['queues']['fraud_flags'] ?? null;

    expect($queue)->toBeArray()
        ->and($queue['count'])->toBe(2)
        ->and($queue['overdue'])->toBe(1)
        ->and($queue['url'])->toBe('/admin/fraud-flags');
})->with(['owner', 'admin']);

it('sends a moderator no fraud queue on the dashboard', function () {
    $response = AF::get(AF::staff('moderator'), '/admin');

    $response->assertOk();
    expect(array_key_exists('fraud_flags', AF::props($response)['queues']))->toBeFalse();
});
