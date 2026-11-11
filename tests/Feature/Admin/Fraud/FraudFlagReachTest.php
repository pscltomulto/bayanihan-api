<?php

use App\Models\AdminUser;
use App\Models\FraudFlag;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminFixtures as AF;
use Tests\Support\TaskFixtures as T;
use Tests\Support\TrustFixtures as R;
use Tests\Support\WalletFixtures as WF;

/*
| Fix round 1 (8b) E2: a suspension taken from a fraud flag is reachable from
| the console, and a flag whose user is already frozen or suspended can be
| marked actioned.
|
| - The flag page links each user to /admin/users/{ulid}?fraud_flag={flag};
|   the user page passes `fraud_flag` (the ulid) only for an open flag that
|   names that user and only to staff who may suspend and manage fraud, and
|   its suspend dialog posts it.
| - POST /admin/fraud-flags/{flag}/action {user, reason} marks an open flag
|   actioned when the named user's cash-out is frozen or they are suspended:
|   one `fraud_action` log on the flag. A user neither frozen nor suspended
|   is 409 INVALID_TRANSITION, a flag no longer open 409 FRAUD_FLAG_NOT_OPEN,
|   a user the flag does not name a validation error on `user`; staff linked
|   to either user are refused with ADMIN_SELF_ACTION. Nothing is written on
|   a refusal.
*/

beforeEach(function () {
    R::boot();
    $this->admin = AF::staff('admin');
    $this->ana = T::poster(500);
    $this->ben = T::poster(500);
    $this->flag = reachFlagRow($this->ana, $this->ben);
});

function reachFlagRow(User $a, User $b, string $status = 'open'): object
{
    $id = DB::table('fraud_flags')->insertGetId([
        'ulid' => strtolower((string) Str::ulid()),
        'kind' => 'pair_trading',
        'user_id' => $a->id,
        'other_user_id' => $b->id,
        'details' => json_encode(['task_ulids' => [], 'count' => 3]),
        'status' => $status,
        'reviewed_by' => $status === 'open' ? null : AF::staff('owner')->id,
        'reviewed_at' => $status === 'open' ? null : now()->subDay(),
        'dedupe_key' => "pair_trading:{$a->id}:{$b->id}",
        'created_at' => now()->subDays(2),
        'updated_at' => now()->subDays(2),
    ]);

    return DB::table('fraud_flags')->where('id', $id)->first();
}

function reachMark(AdminUser $staff, object $flag, User $user): TestResponse
{
    return AF::post($staff, "/admin/fraud-flags/{$flag->ulid}/action", ['user' => $user->ulid, 'reason' => 'Already frozen from the user page'], '/admin/fraud-flags');
}

function reachState(): array
{
    return AF::stateWith('fraud_flags', 'ledger_entries') + ['frozen' => DB::table('wallets')->orderBy('user_id')->pluck('cash_out_frozen', 'user_id')->all()];
}

it('passes an open flag naming the user to the user page (:dataset)', function (string $role) {
    $page = AF::get(AF::staff($role), "/admin/users/{$this->ana->ulid}?fraud_flag={$this->flag->ulid}");

    expect(AF::props($page)['fraud_flag'] ?? null)->toBe($this->flag->ulid);
})->with(['owner', 'admin']);

it('passes no flag for a closed flag, a flag on other users, an unknown ulid or no parameter', function () {
    $closed = reachFlagRow($this->ana, T::poster(0), 'cleared');
    $other = reachFlagRow(T::poster(0), T::poster(0));

    foreach (["?fraud_flag={$closed->ulid}", "?fraud_flag={$other->ulid}", '?fraud_flag='.strtolower((string) Str::ulid()), '?fraud_flag[]=x', ''] as $query) {
        $props = AF::props(AF::get($this->admin, "/admin/users/{$this->ana->ulid}{$query}"));
        expect($props)->toHaveKey('fraud_flag')
            ->and($props['fraud_flag'])->toBeNull("Query {$query}");
    }
});

it('passes no flag to staff who may not suspend, or on their own linked account', function () {
    expect(AF::props(AF::get(AF::staff('moderator'), "/admin/users/{$this->ana->ulid}?fraud_flag={$this->flag->ulid}"))['fraud_flag'])->toBeNull()
        ->and(AF::props(AF::get(AF::staff('owner', linked: $this->ana), "/admin/users/{$this->ana->ulid}?fraud_flag={$this->flag->ulid}"))['fraud_flag'])->toBeNull();
});

it('suspends from the user page with the flag and marks it actioned', function () {
    $ulid = AF::props(AF::get($this->admin, "/admin/users/{$this->ana->ulid}?fraud_flag={$this->flag->ulid}"))['fraud_flag'];

    AF::assertFlashSuccess(AF::post(null, "/admin/users/{$this->ana->ulid}/suspend", ['reason' => 'Pair trading confirmed', 'fraud_flag' => $ulid], "/admin/users/{$this->ana->ulid}"));

    expect(DB::table('fraud_flags')->where('id', $this->flag->id)->value('status'))->toBe('actioned');
    AF::assertLogged($this->admin, 'user_suspend', $this->ana, null, ['fraud_flag' => $this->flag->ulid]);
});

it('links each flagged user to their page with the flag, and the user page posts it with a suspension', function () {
    $index = (string) file_get_contents(resource_path('js/Pages/Admin/FraudFlags/Index.vue'));
    $show = (string) file_get_contents(resource_path('js/Pages/Admin/Users/Show.vue'));

    expect($index)->toContain('?fraud_flag=${flag.ulid}')
        ->and($show)->toContain('fraud_flag: props.fraud_flag');
});

it('marks a flag actioned for a user already frozen or suspended, with one fraud_action log on the flag (:dataset)', function (string $state, string $role) {
    $state === 'frozen' ? WF::freezeCashOut($this->ben) : DB::table('users')->where('id', $this->ben->id)->update(['status' => 'suspended', 'suspended_reason' => 'Scam']);
    $staff = AF::staff($role);
    $wallets = WF::snapshot();

    AF::assertFlashSuccess(reachMark($staff, $this->flag, $this->ben));

    $flag = DB::table('fraud_flags')->where('id', $this->flag->id)->first();
    expect($flag->status)->toBe('actioned')
        ->and((int) $flag->reviewed_by)->toBe($staff->id)
        ->and($flag->reviewed_at)->not->toBeNull()
        ->and(WF::snapshot())->toBe($wallets);
    $log = AF::assertLogged($staff, 'fraud_action', FraudFlag::query()->findOrFail($this->flag->id), ['status' => 'open'], ['status' => 'actioned', 'user' => $this->ben->ulid]);
    expect($log->after)->toMatchArray(['cash_out_frozen' => $state === 'frozen', 'user_status' => $state === 'frozen' ? 'active' : 'suspended']);
})->with(['frozen', 'suspended'])->with(['owner', 'admin']);

it('refuses to mark a flag actioned while the user is neither frozen nor suspended', function () {
    $before = reachState();

    AF::assertFlashError(reachMark($this->admin, $this->flag, $this->ana), 'INVALID_TRANSITION');

    expect(reachState())->toBe($before);
});

it('refuses a flag no longer open (:dataset)', function (string $status) {
    WF::freezeCashOut($this->ana);
    $flag = reachFlagRow($this->ana, T::poster(0), $status);
    $before = reachState();

    AF::assertFlashError(reachMark($this->admin, $flag, $this->ana), 'FRAUD_FLAG_NOT_OPEN');

    expect(reachState())->toBe($before);
})->with(['cleared', 'actioned']);

it('refuses a user the flag does not name', function () {
    $cara = T::poster(0);
    WF::freezeCashOut($cara);
    $before = reachState();

    reachMark($this->admin, $this->flag, $cara)->assertSessionHasErrors('user');

    expect(reachState())->toBe($before);
});

it('refuses staff linked to either user of the flag (:dataset)', function (string $linked) {
    WF::freezeCashOut($this->ana);
    $before = reachState();

    AF::assertSelfRefused(reachMark(AF::staff('owner', linked: $this->{$linked}), $this->flag, $this->ana));

    expect(reachState())->toBe($before);
})->with(['ana', 'ben']);

it('refuses a moderator', function () {
    WF::freezeCashOut($this->ana);
    $before = reachState();

    AF::assertForbidden(reachMark(AF::staff('moderator'), $this->flag, $this->ana));

    expect(reachState())->toBe($before);
});

it('requires a reason and a user', function () {
    WF::freezeCashOut($this->ana);
    $before = reachState();

    AF::post($this->admin, "/admin/fraud-flags/{$this->flag->ulid}/action", [], '/admin/fraud-flags')->assertSessionHasErrors(['user', 'reason']);

    expect(reachState())->toBe($before);
});

it('rolls back the flag when the log write fails', function () {
    WF::freezeCashOut($this->ana);
    $before = reachState();
    AF::failAfterLog();

    reachMark($this->admin, $this->flag, $this->ana)->assertStatus(500);

    expect(reachState())->toBe($before);
});
